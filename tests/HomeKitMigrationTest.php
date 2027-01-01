<?php

declare(strict_types=1);

include_once __DIR__ . '/HomeKitBaseTest.php';

class HomeKitMigrationTest extends HomeKitBaseTest
{
    public function testFreshInstanceNeedsNoMigration(): void
    {
        $bridgeID = IPS_CreateInstance($this->bridgeModuleID);

        $this->assertFalse(IPS\InstanceManager::migrateInstance($bridgeID));
    }

    public function testLegacyPropertyMigration(): void
    {
        $bridgeID = IPS_CreateInstance($this->bridgeModuleID);

        $colorID = IPS_CreateVariable(1 /* Integer */);
        IPS_SetVariableCustomProfile($colorID, '~HexColor');
        IPS_SetVariableCustomAction($colorID, IPS_CreateScript(0 /* PHP */)); //Any valid script will do

        $bridgeInterface = IPS\InstanceManager::getInstanceInterface($bridgeID);

        //Stage the persistence of a pre-2.0 module version
        $bridgeInterface->ApplyPersistence([
            'configuration' => [
                'AccessoryLightbulbColor' => json_encode([
                    [
                        'ID'         => 2,
                        'Name'       => 'Test',
                        'VariableID' => $colorID
                    ]
                ]),
                'ConfigurationNumber' => '7',
                'ConfigurationHash'   => 'legacy'
            ]
        ]);

        $this->assertTrue(IPS\InstanceManager::migrateInstance($bridgeID));

        //The legacy row was merged into the unified property with aid = ID + 1
        $accessories = json_decode(IPS_GetProperty($bridgeID, 'Accessories'), true);
        $this->assertEquals(1, count($accessories));
        $this->assertEquals(1, $accessories[0]['ID']);
        $this->assertEquals('LightbulbColor', $accessories[0]['Type']);
        $this->assertEquals('Test', $accessories[0]['Name']);
        $this->assertEquals($colorID, $accessories[0]['VariableID']);

        //doMigrate of the type ran (BrightnessID was added later)
        $this->assertEquals(0, $accessories[0]['BrightnessID']);

        //Legacy keys are gone, the configuration number moved into its attribute
        $persistence = $bridgeInterface->GetPersistence();
        $this->assertArrayNotHasKey('AccessoryLightbulbColor', $persistence['configuration']);
        $this->assertArrayNotHasKey('ConfigurationNumber', $persistence['configuration']);
        $this->assertArrayNotHasKey('ConfigurationHash', $persistence['configuration']);
        $this->assertEquals(7, $persistence['attributes']['ConfigurationNumber']);

        //A second migration is a no-op
        $this->assertFalse(IPS\InstanceManager::migrateInstance($bridgeID));

        IPS_ApplyChanges($bridgeID);

        //The configuration number was bumped exactly once for the changed accessory set
        $persistence = $bridgeInterface->GetPersistence();
        $this->assertEquals(8, $persistence['attributes']['ConfigurationNumber']);

        //The exported accessories keep their aids (old ID 2 stays aid 2)
        $base = json_decode(file_get_contents(__DIR__ . '/exports/None.json'), true);
        $accessory = json_decode(file_get_contents(__DIR__ . '/exports/LightbulbColor.json'), true);
        $this->assertEquals(array_merge($base, $accessory), $bridgeInterface->DebugAccessories());
    }

    public function testKeyPairAndPairingsMoveIntoAttributes(): void
    {
        $bridgeID = IPS_CreateInstance($this->bridgeModuleID);

        $bridgeInterface = IPS\InstanceManager::getInstanceInterface($bridgeID);

        $keyPair = bin2hex(sodium_crypto_sign_keypair());
        $pairings = json_encode([
            'D8B4A6C0-0000-4000-8000-000000000001' => [
                'publicKey'   => str_repeat('ab', 32),
                'permissions' => 1
            ]
        ]);

        //Stage the persistence of a module version, which kept both inside properties
        $bridgeInterface->ApplyPersistence([
            'configuration' => [
                'AccessoryKeyPair' => $keyPair,
                'Pairings'         => $pairings
            ]
        ]);

        //The kernel only persists the configuration of a migration. Therefore, both values have to stay
        //inside the configuration until ApplyChanges wrote them into the attributes
        $this->assertFalse(IPS\InstanceManager::migrateInstance($bridgeID));
        $persistence = $bridgeInterface->GetPersistence();
        $this->assertEquals($keyPair, $persistence['configuration']['AccessoryKeyPair']);
        $this->assertEquals($pairings, $persistence['configuration']['Pairings']);
        $this->assertNotEquals($keyPair, $persistence['attributes']['AccessoryKeyPair']);

        //An existing pairing survives the update, as the bridge keeps its identity and its controllers
        IPS_ApplyChanges($bridgeID);
        $this->assertEquals($keyPair, $this->getBridgeAttribute($bridgeID, 'AccessoryKeyPair'));
        $this->assertEquals(json_decode($pairings, true), json_decode($this->getBridgeAttribute($bridgeID, 'Pairings'), true));

        //The form offers to pair again
        $this->assertEquals(['PairNow' => false, 'PairAgain' => true], $this->getPairButtons($bridgeID));

        //Pairings changed afterwards are not overwritten by the legacy property
        $persistence = $bridgeInterface->GetPersistence();
        $persistence['attributes']['Pairings'] = '[]';
        $bridgeInterface->ApplyPersistence($persistence);
        IPS_ApplyChanges($bridgeID);
        $this->assertEquals('[]', $this->getBridgeAttribute($bridgeID, 'Pairings'));
        $this->assertEquals($keyPair, $this->getBridgeAttribute($bridgeID, 'AccessoryKeyPair'));

        //The next start empties the legacy properties, as the attributes reached the persistence
        $this->assertTrue(IPS\InstanceManager::migrateInstance($bridgeID));
        $persistence = $bridgeInterface->GetPersistence();
        $this->assertEquals('', $persistence['configuration']['AccessoryKeyPair']);
        $this->assertEquals('', $persistence['configuration']['Pairings']);
        $this->assertEquals($keyPair, $persistence['attributes']['AccessoryKeyPair']);

        IPS_ApplyChanges($bridgeID);
        $this->assertEquals($keyPair, $this->getBridgeAttribute($bridgeID, 'AccessoryKeyPair'));
        $this->assertEquals('[]', $this->getBridgeAttribute($bridgeID, 'Pairings'));

        //A further migration is a no-op
        $this->assertFalse(IPS\InstanceManager::migrateInstance($bridgeID));
    }

    public function testPairingDoesNotModifyProperties(): void
    {
        $bridgeID = $this->createBridge();

        $bridgeInterface = IPS\InstanceManager::getInstanceInterface($bridgeID);

        $configuration = $bridgeInterface->GetConfiguration();
        $this->assertEquals('', json_decode($configuration, true)['AccessoryKeyPair']);
        $this->assertEquals('', json_decode($configuration, true)['Pairings']);
        $this->assertEquals(['PairNow' => true, 'PairAgain' => false], $this->getPairButtons($bridgeID));

        $controller = $this->pairBridge($bridgeID);

        //The pairing is stored without touching the configuration
        $this->assertEquals($configuration, $bridgeInterface->GetConfiguration());
        $this->assertEquals([$controller->getControllerID()], array_keys(json_decode($this->getBridgeAttribute($bridgeID, 'Pairings'), true)));
        $this->assertEquals(['PairNow' => false, 'PairAgain' => true], $this->getPairButtons($bridgeID));

        //Restarting the pairing removes it again
        $bridgeInterface->RestartPairing();
        $this->assertEquals('[]', $this->getBridgeAttribute($bridgeID, 'Pairings'));
        $this->assertEquals(['PairNow' => true, 'PairAgain' => false], $this->getPairButtons($bridgeID));
    }

    public function testApplyChangesDoesNotModifyProperties(): void
    {
        $bridgeID = IPS_CreateInstance($this->bridgeModuleID);

        $boolID = IPS_CreateVariable(0 /* Boolean */);
        IPS_SetVariableCustomAction($boolID, IPS_CreateScript(0 /* PHP */)); //Any valid script will do

        IPS_SetProperty($bridgeID, 'Accessories', json_encode([
            [
                'ID'         => 1,
                'Type'       => 'LightbulbSwitch',
                'Name'       => 'Test',
                'VariableID' => $boolID
            ]
        ]));
        IPS_ApplyChanges($bridgeID);

        $bridgeInterface = IPS\InstanceManager::getInstanceInterface($bridgeID);

        $configuration = $bridgeInterface->GetConfiguration();
        $persistence = $bridgeInterface->GetPersistence();

        //Repeated applies neither modify properties nor bump the configuration number
        IPS_ApplyChanges($bridgeID);
        IPS_ApplyChanges($bridgeID);

        $this->assertEquals($configuration, $bridgeInterface->GetConfiguration());
        $this->assertEquals($persistence, $bridgeInterface->GetPersistence());

        //The first accessory of a fresh install gets ID 1, which becomes aid 2 next to the bridge
        $aids = array_column($bridgeInterface->DebugAccessories(), 'aid');
        $this->assertEquals([1, 2], $aids);
    }

    //Visibility of the pair buttons inside the configuration form
    private function getPairButtons(int $bridgeID): array
    {
        $buttons = [];
        $collect = function (array $items) use (&$collect, &$buttons)
        {
            foreach ($items as $item) {
                if (in_array($item['name'] ?? '', ['PairNow', 'PairAgain'])) {
                    $buttons[$item['name']] = $item['visible'];
                }
                $collect($item['items'] ?? []);
            }
        };
        $collect(json_decode(IPS_GetConfigurationForm($bridgeID), true)['elements']);

        return $buttons;
    }
}
