<?php

declare(strict_types=1);

include_once __DIR__ . '/../libs/DNSSDModule.php';
include_once __DIR__ . '/pairings.php';
include_once __DIR__ . '/codes.php';
include_once __DIR__ . '/manager.php';
include_once __DIR__ . '/session.php';
include_once __DIR__ . '/hap.php';
include_once __DIR__ . '/simulate.php';
include_once __DIR__ . '/helper/autoload.php';
include_once __DIR__ . '/characteristics/autoload.php';
include_once __DIR__ . '/services/autoload.php';
include_once __DIR__ . '/accessories/autoload.php';

class HomeKitBridge extends DNSSDModule
{
    use Simulate;
    //Milliseconds to wait for a session, which another thread is using
    private const sessionTimeout = 15000;

    //Milliseconds to wait for the queue of changes. It is only locked for a few operations
    private const queueTimeout = 1000;
    private $pairings = null;
    private $codes = null;
    private $manager = null;

    public function __construct(int $InstanceID)
    {
        parent::__construct($InstanceID, '', '', '', '', 0, []);

        //Prepare a few basics
        $this->pairings = new HomeKitPairings(
            function ($Message, $Data, $Type)
            {
                $this->SendDebug($Message, $Data, $Type);
            },
            function ()
            {
                return json_decode($this->ReadAttributeString('Pairings'), true);
            },
            function ($Pairings)
            {
                $this->WriteAttributeString('Pairings', json_encode($Pairings));
                $this->onPairingsChanged();
            }
        );
        $this->codes = new HomeKitCodes(
            $this->InstanceID,
            function ($Message, $Data, $Type)
            {
                $this->SendDebug($Message, $Data, $Type);
            },
            function ($Name)
            {
                return $this->GetBuffer($Name);
            },
            function ($Name, $Value)
            {
                $this->SetBuffer($Name, $Value);
            }
        );
        $this->manager = new HomeKitManager(
            $this->InstanceID,
            function ($Name, $Value)
            {
                $this->RegisterPropertyString($Name, $Value);
            },
            function ($ID)
            {
                $this->RegisterReference($ID);
            },
            function ($Export)
            {
                $this->onAccessoriesExported($Export);
            }
        );
    }

    public function Create(): void
    {

        //Never delete this line!
        parent::Create();

        $this->RegisterPropertyString('BridgeID', implode(':', array_slice(str_split(strtoupper(md5(IPS_GetLicensee())), 2), 0, 6)));
        $this->RegisterPropertyString('BridgeName', 'Symcon');
        $this->RegisterPropertyInteger('BridgePort', 34587);

        //Long term key pair of the bridge and the controllers paired with it. Both are no user configuration
        $this->RegisterAttributeString('AccessoryKeyPair', bin2hex(sodium_crypto_sign_keypair()));
        $this->RegisterAttributeString('Pairings', '[]');

        //Previous versions kept both inside properties. ApplyChanges copies them into the attributes
        $this->RegisterPropertyString('AccessoryKeyPair', '');
        $this->RegisterPropertyString('Pairings', '');

        //Advertised as s#. Incremented when the state changes while no controller is connected
        $this->RegisterAttributeInteger('CurrentStateNumber', 1);

        //Multiple state changes only increment the state number once, until a controller connects again
        $this->RegisterAttributeBoolean('StateNumberPending', false);

        //Incremented whenever the exported accessories change, so controllers reload them
        $this->RegisterAttributeInteger('ConfigurationNumber', 0);
        $this->RegisterAttributeString('ConfigurationHash', '');

        //Links the setup QR code to this bridge via the sh TXT record
        $this->RegisterAttributeString('SetupID', '');

        //Highest accessory ID ever used. IDs of deleted accessories must not be assigned again (HAP 2.6.1)
        $this->RegisterAttributeInteger('HighestID', 0);

        $this->RegisterTimer('Cleanup', 0, 'HK_Cleanup($_IPS["TARGET"]);');

        //Each accessory is allowed to register properties for persistent data
        $this->manager->registerProperties();

        //Create special profile for SecuritySystem
        if (!IPS_VariableProfileExists('SecuritySystem.HomeKit')) {
            // We need to add a static locale.json because $this->Translate does not load translations for $this->GetConfigurationForm
            IPS_CreateVariableProfile('SecuritySystem.HomeKit', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileAssociation('SecuritySystem.HomeKit', 0, $this->Translate('Stay'), '', -1);
            IPS_SetVariableProfileAssociation('SecuritySystem.HomeKit', 1, $this->Translate('Away'), '', -1);
            IPS_SetVariableProfileAssociation('SecuritySystem.HomeKit', 2, $this->Translate('Night'), '', -1);
            IPS_SetVariableProfileAssociation('SecuritySystem.HomeKit', 3, $this->Translate('Disarm'), '', -1);
        }
    }

    public function Migrate(string $JSONData): string
    {

        //Never delete this line!
        parent::Migrate($JSONData);

        //Merges the legacy per-type accessory properties into the unified 'Accessories' property
        //and moves the configuration number into its attribute
        $persistence = HomeKitManager::migratePersistence(json_decode($JSONData, true));

        if ($persistence === null) {
            return '';
        }

        return json_encode($persistence);
    }

    public function GetCompatibleParents(): string
    {

        //Each bridge requires its own ServerSocket
        return json_encode([
            'type'      => 'require',
            'moduleIDs' => ['{8062CF2B-600E-41D6-AD4B-1BA66C32D6ED}']
        ]);
    }

    public function GetConfigurationForParent(): string
    {
        return json_encode([
            'Port'   => $this->ReadPropertyInteger('BridgePort'),
            'UseSSL' => false,
        ]);
    }

    public function GetConfigurationForm(): string
    {
        $hasPairings = $this->pairings->hasPairings();

        //Two buttons, as only the visibility can be switched while the form is open (see onPairingsChanged)
        $pairButtons = [
            [
                'type'    => 'Button',
                'name'    => 'PairNow',
                'caption' => 'Pair now',
                'visible' => !$hasPairings,
                'onClick' => 'HK_RestartPairing($id);'
            ],
            [
                'type'    => 'Button',
                'name'    => 'PairAgain',
                'caption' => 'Pair again',
                'visible' => $hasPairings,
                'confirm' => 'Pairing again will remove the current pairing and create a new one. Only one pairing can exist at a time. To share your HomeKit devices with other people, invite them to your HomeKit home.',
                'onClick' => 'HK_RestartPairing($id);'
            ]
        ];

        $dnssd = [
            [
                'type'  => 'RowLayout',
                'items' => [
                    $pairButtons[0],
                    $pairButtons[1],
                    [
                        'type'    => 'Label',
                        'caption' => '',
                        'width'   => '20px'
                    ],
                    [
                        'type'    => 'PopupButton',
                        'caption' => 'Expert options',
                        'popup'   => [
                            'caption' => 'Expert options',
                            'items'   => [
                                [
                                    'type'    => 'Label',
                                    'caption' => 'These options are for experts only! Do not touch!'
                                ],
                                [
                                    'type'    => 'Label',
                                    'caption' => 'After changing the name please delete the old entry in the DNS-SD control'
                                ],
                                [
                                    'type'    => 'ValidationTextBox',
                                    'caption' => 'Name',
                                    'name'    => 'BridgeName'
                                ],
                                [
                                    'type'    => 'ValidationTextBox',
                                    'caption' => 'ID',
                                    'name'    => 'BridgeID'
                                ],
                                [
                                    'type'    => 'NumberSpinner',
                                    'caption' => 'Port',
                                    'name'    => 'BridgePort'
                                ]
                            ]
                        ]
                    ]
                ]
            ],
            [
                'type'    => 'PopupAlert',
                'name'    => 'PairingAlert',
                'visible' => false,
                'popup'   => [
                    'caption' => 'Pair with HomeKit',
                    'items'   => [
                        [
                            'type'        => 'QrCode',
                            'name'        => 'PairingQR',
                            'source'      => '',
                            'description' => false,
                            'center'      => true
                        ],
                        [
                            'type'    => 'Label',
                            'name'    => 'PairingCode',
                            'caption' => '',
                            'bold'    => true
                        ],
                        [
                            'type'    => 'Label',
                            'caption' => 'Scan the QR code with the camera of your iOS device or enter the setup code manually in the Home app. The code is valid for 5 minutes.'
                        ]
                    ]
                ]
            ]
        ];

        $translations = [
            'de' => [
                'Name'                                                                                                                                                                                         => 'Name',
                'ID'                                                                                                                                                                                           => 'ID',
                'Port'                                                                                                                                                                                         => 'Port',
                'Name is required to consist only of letters and numbers!'                                                                                                                                     => 'Name darf nur aus Buchstaben und Zahlen bestehen!',
                'ID is not a valid MAC style address!'                                                                                                                                                         => 'ID muss wie eine MAC Adresse aussehen!',
                'OK!'                                                                                                                                                                                          => 'OK!',
                'Pair now'                                                                                                                                                                                     => 'Jetzt koppeln',
                'Pair again'                                                                                                                                                                                   => 'Erneut koppeln',
                'Pair with HomeKit'                                                                                                                                                                            => 'Mit HomeKit koppeln',
                'Scan the QR code with the camera of your iOS device or enter the setup code manually in the Home app. The code is valid for 5 minutes.'                                                       => 'Den QR-Code mit der Kamera des iOS-Geräts scannen oder den Code manuell in der Home-App eingeben. Der Code ist für maximal 5 Minuten gültig.',
                'Pairing again will remove the current pairing and create a new one. Only one pairing can exist at a time. To share your HomeKit devices with other people, invite them to your HomeKit home.' => 'Erneutes Koppeln entfernt die bestehende Kopplung und erstellt eine neue. Es kann immer nur eine Kopplung gleichzeitig bestehen. Um HomeKit-Geräte mit weiteren Personen zu teilen, müssen diese in das HomeKit Zuhause eingeladen werden.',
                'These options are for experts only! Do not touch!'                                                                                                                                            => 'Diese Einstellungen sind nur für Experten. Nicht anfassen!',
                'Expert options'                                                                                                                                                                               => 'Expertenoptionen',
                'After changing the name please delete the old entry in the DNS-SD control'                                                                                                                    => 'Nach einer Namensänderung muss der alte Eintrag im DNS-SD Control manuell gelöscht werden',
                'Our parent instance (ServerSocket) is not active!'                                                                                                                                            => 'Die übergeordnete Instanz (ServerSocket) ist nicht aktiv!',
                // SecuritySystem
                'Stay'   => 'Zuhause',
                'Away'   => 'Abwesend',
                'Night'  => 'Nacht',
                'Disarm' => 'Aus',
            ]
        ];

        $formFront = [
            'elements'     => [],
            'translations' => $translations
        ];

        $formBack = [
            'elements' => $dnssd
        ];

        return json_encode(array_merge_recursive($formFront, $this->manager->getConfigurationForm($this->ReadAttributeInteger('HighestID') + 1), $formBack));
    }

    public function ForwardData(string $JSONString): string
    {
        return '';
    }

    public function ReceiveData(string $JSONString): string
    {
        $data = json_decode($JSONString);

        //Decode buffer (IPSModuleStrict transports the data flow HEX encoded)
        $buffer = hex2bin($data->Buffer);

        //Show some debug data
        switch ($data->Type) {
            case 0: /* Data */
                $this->SendDebug('HomeKit ' . $data->ClientIP . ':' . $data->ClientPort, 'Received: ' . $buffer, 0);
                break;
            case 1: /* Connected */
                $this->SendDebug('HomeKit ' . $data->ClientIP . ':' . $data->ClientPort, 'Connected', 0);
                return '';
            case 2: /* Disconnected */
                $this->SendDebug('HomeKit ' . $data->ClientIP . ':' . $data->ClientPort, 'Disconnected', 0);
                $this->removeSession($data->ClientIP, $data->ClientPort);
                return '';
        }

        //Messages to a session (responses and events) have to be encrypted in order, each with its own counter.
        //MessageSink runs on another thread, therefore every access to a session is serialized
        $semaphore = $this->getSessionSemaphore($data->ClientIP, $data->ClientPort);
        if (!IPS_SemaphoreEnter($semaphore, self::sessionTimeout)) {
            $this->SendDebug('HomeKit ' . $data->ClientIP . ':' . $data->ClientPort, 'Session is busy. Dropping data!', 0);
            return '';
        }

        try {
            //Get Session for ClientIP/ClientPort
            $session = $this->getSession($data->ClientIP, $data->ClientPort);

            //Add new data and process it inside the session
            $response = $session->processData($buffer);

            //A controller is connected again, so the next state change while disconnected has to increment the state number
            if ($session->isEncrypted() && $this->ReadAttributeBoolean('StateNumberPending')) {
                $this->WriteAttributeBoolean('StateNumberPending', false);
            }

            //Save session for ClientIP/ClientPort before sending. The counters have to stay in sync, even if sending fails
            $this->setSession($data->ClientIP, $data->ClientPort, $session);

            //Only if we have a valid response
            if ($response !== '') {
                $this->sendToClient($data->ClientIP, $data->ClientPort, $response);
            }
        } catch (Throwable $e) {
            //The session answers failed requests itself. This is the last resort, e.g. if the parent is gone
            $this->SendDebug('HomeKit ' . $data->ClientIP . ':' . $data->ClientPort, 'Processing failed: ' . $e->getMessage(), 0);
            $this->LogMessage('Processing data of ' . $data->ClientIP . ':' . $data->ClientPort . ' failed: ' . $e->getMessage(), KL_ERROR);
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }

        //Changes which happened while processing (e.g. caused by a write) were queued. They are sent after the response
        $this->drainQueue($data->ClientIP, $data->ClientPort);

        return '';
    }

    public function Cleanup(): void
    {

        //This function is used to properly disconnect sessions after any responses were send
        foreach ($this->getSessionClients() as list($clientIP, $clientPort)) {
            $json = json_decode($this->GetBuffer($clientIP . ':' . $clientPort));
            if (isset($json->locked) && $json->locked) {

                //Send disconnect request
                $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Requesting disconnect...', 0);
                $this->SendDataToParent(json_encode(['DataID' => '{C8792760-65CF-4C53-B5C7-A30FCC84FEFE}', 'Buffer' => '', 'ClientIP' => $clientIP, 'ClientPort' => $clientPort, 'Type' => 2 /* Disconnect */]));

                //Remove session
                $this->removeSession($clientIP, $clientPort);
            }
        }

        //Deactivate cleanup timer
        $this->SetTimerInterval('Cleanup', 0);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if (($Message == IPS_KERNELMESSAGE) && ($Data[0] == KR_READY)) {

            //The state number has to be incremented by one after every restart
            if ($this->pairings->hasPairings()) {
                $this->incrementStateNumber();
            }

            //Update DNSSD parameters before the service is registered
            $this->UpdateDNSSD();
        }

        //Most characteristics only need changes. Some (e.g. button presses) are relevant on every update
        if (($Message == VM_UPDATE) && ($Data[1] /* Changed */ || $this->notifiesOnUpdate($SenderID))) {
            if ($this->isControllerConnected()) {
                //Connected controllers receive events
                $this->processNotifications($SenderID, $Data[0] /* Value */, $Data[1] /* Changed */);
            } else {
                //Disconnected controllers detect changes via the state number
                $this->processDisconnectedStateChange();
            }
        }

        // Diese Zeile nicht löschen
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
    }

    public function ApplyChanges(): void
    {

        // Diese Zeile nicht löschen
        parent::ApplyChanges();

        // Keep the identity and the controllers of a bridge, which was paired with a previous version
        $this->migrateLegacyPairing();

        // Remove all References
        // updateAccessories will register the new ones
        $refs = $this->GetReferenceList();
        foreach ($refs as $ref) {
            $this->UnregisterReference($ref);
        }

        // Validate accessories and register object references
        $this->manager->updateAccessories();

        // Never decreases, so the list continues above the IDs of deleted accessories
        $highestID = max($this->ReadAttributeInteger('HighestID'), $this->manager->getHighestAccessoryID());
        if ($highestID != $this->ReadAttributeInteger('HighestID')) {
            $this->WriteAttributeInteger('HighestID', $highestID);
        }

        // Structure changes of the attribute database require a new configuration number
        if ($this->updateConfigurationNumber($this->manager->getAccessories())) {

            // Subscriptions might be invalid after accessories changed. Clients will resubscribe
            $this->clearSessionSubscriptions();
        }

        $this->updateMessageRegistrations();

        $this->announce();
    }

    public function RestartPairing(): string
    {

        //Check if our parent instance (ServerSocket) is connected and active
        $pid = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if (($pid == 0) || (IPS_GetInstance($pid)['InstanceStatus'] != 102 /* IS_ACTIVE */)) {
            echo $this->Translate('Our parent instance (ServerSocket) is not active!');

            return '';
        }

        //The setup ID links the QR code to this bridge via the sh TXT record
        $setupID = '';
        for ($i = 0; $i < 4; $i++) {
            $setupID .= substr('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ', random_int(0, 35), 1);
        }
        $this->WriteAttributeString('SetupID', $setupID);

        //Remove all pairings before starting the pairing process
        //This announces that we are fresh and ready to go, including the new setup ID
        $this->pairings->clearPairings();

        //Only generate new setup code when required
        $setupCode = $this->codes->getSetupCode();
        if (!$setupCode) {
            $this->SendDebug('HomeKitPairing', 'Creating new setup code for pairing process!', 0);
            $setupCode = $this->codes->generateSetupCode();
        }

        //Reformat to new UI format of newer iOS Versions (leave old format as-is for correct salt calculation)
        $displayCode = str_replace('-', '', $setupCode);
        $displayCode = substr($displayCode, 0, 4) . '-' . substr($displayCode, 4, 4);

        //Show the QR code and the setup code in the pairing popup
        $this->UpdateFormField('PairingQR', 'source', $this->buildSetupURI($setupCode, $setupID));
        $this->UpdateFormField('PairingCode', 'caption', $displayCode);
        $this->UpdateFormField('PairingAlert', 'visible', true);

        return $displayCode;
    }

    // This is just required for testing
    protected function getTime(): int
    {
        return time();
    }

    //Builds the X-HM:// setup URI which iOS devices can pair from via QR code
    private function buildSetupURI(string $setupCode, string $setupID): string
    {

        //45-bit payload: version (3 bit) | reserved (4 bit) | category (8 bit) | flags (4 bit) | setup code (27 bit)
        $payload = 0;
        $payload |= 2 /* Bridge */ << 31;
        $payload |= (1 << 1) /* IP pairing */ << 27;
        $payload |= intval(str_replace('-', '', $setupCode)) & 0x7FFFFFF;

        //Encode as base36, padded to 9 characters
        $encoded = strtoupper(str_pad(base_convert(strval($payload), 10, 36), 9, '0', STR_PAD_LEFT));

        return 'X-HM://' . $encoded . $setupID;
    }

    private function UpdateDNSSD(): void
    {

        // Verify name compliance
        if (ctype_alnum($this->ReadPropertyString('BridgeName')) === false) {
            echo $this->Translate('Name is required to consist only of letters and numbers!');
        }

        // Verify id compliance
        if (filter_var($this->ReadPropertyString('BridgeID'), FILTER_VALIDATE_MAC) === false) {
            echo $this->Translate('ID is not a valid MAC style address!');
        }

        // Update DNSSD Service parameters. Publishing them is done via AnnounceService
        $this->UpdateService(
            $this->ReadPropertyString('BridgeName'),
            '_hap._tcp',
            '',
            '',
            $this->ReadPropertyInteger('BridgePort'),
            $this->buildTXTRecords()
        );
    }

    private function buildTXTRecords(): array
    {
        $txtRecords = [
            'md=' . $this->ReadPropertyString('BridgeName'),
            'pv=1.1',
            'id=' . $this->ReadPropertyString('BridgeID'),
            'c#=' . $this->ReadAttributeInteger('ConfigurationNumber'),
            's#=' . $this->ReadAttributeInteger('CurrentStateNumber'),
            'ff=0', /* Switch to 1 when we have a MFi certificate */
            'ci=2',
            'sf=' . ($this->pairings->hasPairings() ? '0' : '1') /* Do not allow more than one pairing */
        ];

        //Lets iOS devices match the setup QR code to this bridge
        $setupID = $this->ReadAttributeString('SetupID');
        if ($setupID != '') {
            $txtRecords[] = 'sh=' . base64_encode(substr(hash('sha512', $setupID . $this->ReadPropertyString('BridgeID'), true), 0, 4));
        }

        return $txtRecords;
    }

    private function removeSession(string $clientIP, int $clientPort): void
    {
        $semaphore = $this->getSessionSemaphore($clientIP, $clientPort);
        if (!IPS_SemaphoreEnter($semaphore, self::sessionTimeout)) {
            $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Session is busy. Cannot remove session!', 0);
            return;
        }

        try {
            $this->SetBuffer($clientIP . ':' . $clientPort, '');
            $this->takeQueue($clientIP, $clientPort);
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    private function getSession(string $clientIP, int $clientPort): HomeKitSession
    {
        $data = $this->GetBuffer($clientIP . ':' . $clientPort);

        $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Read Session: ' . $data, 0);

        return new HomeKitSession(
            function ($Message, $Data, $Type)
            {
                $this->SendDebug($Message, $Data, $Type);
            },
            function ($VariableID)
            {
                $this->RegisterMessage($VariableID, VM_UPDATE);
            },
            $this->pairings,
            $this->codes,
            $this->manager,
            $this->ReadPropertyString('BridgeID'),
            hex2bin($this->ReadAttributeString('AccessoryKeyPair')),
            $data,
            function ($Identifier)
            {
                $this->terminateSessions($Identifier);
            }
        );
    }

    private function setSession(string $clientIP, int $clientPort, HomeKitSession $session): void
    {
        $data = $session->__toString();

        $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Write Session: ' . $data, 0);

        if (!($session instanceof HomeKitSession)) {
            throw new Exception('HomeKitSession expected as parameter type!');
        }

        $this->SetBuffer($clientIP . ':' . $clientPort, $data);
    }

    private function terminateSessions(string $Identifier): void
    {
        $this->SendDebug('HomeKit', 'Terminate Sessions: ' . $Identifier, 0);

        foreach ($this->getSessionClients() as list($clientIP, $clientPort)) {
            $json = json_decode($this->GetBuffer($clientIP . ':' . $clientPort));
            if (isset($json->identifier) && ($json->identifier == $Identifier)) {
                //this will lock the session for further communication. A session processing a request
                //(e.g. the one removing its own pairing) locks itself after its response
                $this->enqueue($clientIP, $clientPort, ['type' => 'lock']);
                $this->drainQueue($clientIP, $clientPort);
            }
        }

        //Activate cleanup timer
        $this->SetTimerInterval('Cleanup', 3 * 1000);
    }

    private function processNotifications(int $VariableID, mixed $Value, bool $Changed): void
    {
        $this->SendDebug('Notify Event', 'VariableID ' . $VariableID . ' = ' . var_export($Value, true), 0);
        foreach ($this->getSessionClients() as list($clientIP, $clientPort)) {
            //Never wait here: MessageSink runs on the message thread of the kernel. A session which is
            //processing a request sends the notification after its response
            $this->enqueue($clientIP, $clientPort, ['type' => 'notify', 'variable' => $VariableID, 'value' => $Value, 'changed' => $Changed]);
            $this->drainQueue($clientIP, $clientPort);
        }
    }

    private function processDisconnectedStateChange(): void
    {

        //Only paired accessories advertise state changes, and only once until a controller connects again
        if (!$this->pairings->hasPairings() || $this->ReadAttributeBoolean('StateNumberPending')) {
            return;
        }

        $this->WriteAttributeBoolean('StateNumberPending', true);
        $this->incrementStateNumber();

        $this->UpdateDNSSD();
        $this->AnnounceService();
    }

    private function incrementStateNumber(): void
    {

        //Must have a range of 1-65535 and wrap to 1 when it overflows
        $this->WriteAttributeInteger('CurrentStateNumber', ($this->ReadAttributeInteger('CurrentStateNumber') % 65535) + 1);
    }

    private function updateConfigurationNumber(array $export): bool
    {
        $hash = HomeKitManager::getConfigurationHash($export);
        if ($this->ReadAttributeString('ConfigurationHash') == $hash) {
            return false;
        }

        $this->WriteAttributeString('ConfigurationHash', $hash);

        //Must have a range of 1-65535 and wrap to 1 when it overflows
        $this->WriteAttributeInteger('ConfigurationNumber', ($this->ReadAttributeInteger('ConfigurationNumber') % 65535) + 1);

        return true;
    }

    //Called while serving the attribute database to a controller
    private function onAccessoriesExported(array $export): void
    {
        if ($this->updateConfigurationNumber($export)) {
            $this->updateMessageRegistrations();
            $this->announce();
        }
    }

    //Only variables backing a characteristic with notifications are relevant for events and the state number
    private function updateMessageRegistrations(): void
    {
        $variableIDs = $this->manager->getNotifyVariableIDs();

        //Kept for MessageSink, which must not build all accessories on every update
        $this->SetBuffer('UpdateNotifyVariables', json_encode($this->manager->getNotifyVariableIDs(true)));

        foreach ($this->GetMessageList() as $senderID => $messages) {
            if (in_array(VM_UPDATE, $messages) && !in_array($senderID, $variableIDs)) {
                $this->UnregisterMessage($senderID, VM_UPDATE);
            }
        }

        foreach ($variableIDs as $variableID) {
            $this->RegisterMessage($variableID, VM_UPDATE);
        }
    }

    private function notifiesOnUpdate(int $VariableID): bool
    {
        return in_array($VariableID, json_decode($this->GetBuffer('UpdateNotifyVariables'), true) ?: []);
    }

    //A controller is connected, as soon as at least one secure session exists
    private function isControllerConnected(): bool
    {
        foreach ($this->GetBufferList() as $name) {
            //check for a colon, which indicates an ip / port combination
            if (strpos($name, ':') === false) {
                continue;
            }

            $json = json_decode($this->GetBuffer($name), true);
            if (($json['encrypted'] ?? false) && !($json['locked'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    //Called whenever a pairing was added or removed
    private function migrateLegacyPairing(): void
    {
        $keyPair = $this->ReadPropertyString('AccessoryKeyPair');

        //Nothing to migrate or already migrated. Migrate will empty the properties on the next start
        if (($keyPair === '') || ($keyPair === $this->ReadAttributeString('AccessoryKeyPair'))) {
            return;
        }

        $this->WriteAttributeString('AccessoryKeyPair', $keyPair);

        $pairings = json_decode($this->ReadPropertyString('Pairings'), true);
        $this->WriteAttributeString('Pairings', json_encode(is_array($pairings) ? $pairings : []));
    }

    private function onPairingsChanged(): void
    {

        //The pairing status (sf) is part of the TXT records
        $this->announce();

        //Reloading the form would close the pairing popup right after it was opened
        $hasPairings = $this->pairings->hasPairings();
        $this->UpdateFormField('PairNow', 'visible', !$hasPairings);
        $this->UpdateFormField('PairAgain', 'visible', $hasPairings);

        //The popup is not required anymore once a controller completed the pairing
        if ($hasPairings) {
            $this->UpdateFormField('PairingAlert', 'visible', false);
        }
    }

    private function announce(): void
    {

        //Re-publishing changed records while no controller is connected is a state change as well
        if ((IPS_GetKernelRunlevel() == KR_READY) && $this->pairings->hasPairings() && !$this->isControllerConnected()) {
            $withoutStateNumber = function (array $records)
            {
                return array_values(array_filter($records, function ($record)
                {
                    return strpos($record, 's#=') !== 0;
                }));
            };

            $published = $this->GetPublishedTXTRecords($this->ReadPropertyString('BridgeName'));
            if (($published !== null) && ($withoutStateNumber($published) != $withoutStateNumber($this->buildTXTRecords()))) {
                $this->incrementStateNumber();
            }
        }

        $this->UpdateDNSSD();
        $this->AnnounceService();
    }

    private function clearSessionSubscriptions(): void
    {
        foreach ($this->getSessionClients() as list($clientIP, $clientPort)) {
            //Just clear it. Client will resubscribe
            $this->enqueue($clientIP, $clientPort, ['type' => 'clear']);
            $this->drainQueue($clientIP, $clientPort);
        }
    }

    //Sessions are stored in buffers named ClientIP:ClientPort. Other buffers (e.g. SetupCode) have no colon
    private function getSessionClients(): array
    {
        $clients = [];
        foreach ($this->GetBufferList() as $name) {
            $position = strrpos($name, ':');
            if (($position === false) || ($this->GetBuffer($name) === '')) {
                continue;
            }
            $clients[] = [substr($name, 0, $position), intval(substr($name, $position + 1))];
        }
        return $clients;
    }

    private function getSessionSemaphore(string $clientIP, int $clientPort): string
    {
        return 'HomeKit.' . $this->InstanceID . '.' . $clientIP . ':' . $clientPort;
    }

    //The queue of changes, which still have to be applied to a session. Its name must not contain a colon
    private function getQueueName(string $clientIP, int $clientPort): string
    {
        return 'Queue ' . $clientIP . ' ' . $clientPort;
    }

    private function enqueue(string $clientIP, int $clientPort, array $item): void
    {
        $semaphore = 'HomeKit.' . $this->InstanceID . '.Queue';
        if (!IPS_SemaphoreEnter($semaphore, self::queueTimeout)) {
            $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Queue is busy. Dropping ' . $item['type'] . '!', 0);
            return;
        }

        try {
            $queue = json_decode($this->GetBuffer($this->getQueueName($clientIP, $clientPort)), true) ?: [];
            $queue[] = $item;
            $this->SetBuffer($this->getQueueName($clientIP, $clientPort), json_encode($queue));
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    private function takeQueue(string $clientIP, int $clientPort): array
    {
        $semaphore = 'HomeKit.' . $this->InstanceID . '.Queue';
        if (!IPS_SemaphoreEnter($semaphore, self::queueTimeout)) {
            $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Queue is busy. Cannot take queue!', 0);
            return [];
        }

        try {
            $queue = json_decode($this->GetBuffer($this->getQueueName($clientIP, $clientPort)), true) ?: [];
            $this->SetBuffer($this->getQueueName($clientIP, $clientPort), '');
            return $queue;
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    //Requires the session semaphore
    private function applyQueue(string $clientIP, int $clientPort, HomeKitSession $session, array $queue): void
    {
        foreach ($queue as $item) {
            //A failing item must not prevent saving the session. Events which were sent already advanced its counter
            try {
                switch ($item['type']) {
                    case 'notify':
                        $response = $session->notifyVariable($item['variable'], $item['value'], $item['changed']);
                        if ($response !== '') {
                            $this->sendToClient($clientIP, $clientPort, $response);
                        }
                        break;
                    case 'clear':
                        $session->clearSubscriptions();
                        break;
                    case 'lock':
                        $session->lock();
                        break;
                }
            } catch (Throwable $e) {
                $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Processing ' . $item['type'] . ' failed: ' . $e->getMessage(), 0);
            }
        }
    }

    //Applies queued changes, unless the session is busy. Whoever holds the session applies them instead
    private function drainQueue(string $clientIP, int $clientPort): void
    {
        $semaphore = $this->getSessionSemaphore($clientIP, $clientPort);
        while ($this->GetBuffer($this->getQueueName($clientIP, $clientPort)) !== '') {
            if (!IPS_SemaphoreEnter($semaphore, 0)) {
                return;
            }

            try {
                $queue = $this->takeQueue($clientIP, $clientPort);

                //The session might have been removed in the meantime
                if (($this->GetBuffer($clientIP . ':' . $clientPort) !== '') && (count($queue) > 0)) {
                    $session = $this->getSession($clientIP, $clientPort);
                    $this->applyQueue($clientIP, $clientPort, $session, $queue);
                    $this->setSession($clientIP, $clientPort, $session);
                }
            } finally {
                IPS_SemaphoreLeave($semaphore);
            }
        }
    }

    private function sendToClient(string $clientIP, int $clientPort, string $data): void
    {
        $this->SendDebug('HomeKit ' . $clientIP . ':' . $clientPort, 'Transmit: ' . $data, 0);
        $this->SendDataToParent(json_encode(['DataID' => '{C8792760-65CF-4C53-B5C7-A30FCC84FEFE}', 'Buffer' => bin2hex($data), 'ClientIP' => $clientIP, 'ClientPort' => $clientPort, 'Type' => 0 /* Data */]));
    }
}
