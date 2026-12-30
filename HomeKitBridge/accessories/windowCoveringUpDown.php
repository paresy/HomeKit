<?php

declare(strict_types=1);

class HAPAccessoryWindowCoveringUpDown extends HAPAccessoryBase
{
    use HelperSetDevice;

    public function __construct($data)
    {
        parent::__construct(
            $data,
            [
                new HAPServiceAccessoryInformation(),
                new HAPServiceWindowCovering()
            ]
        );
    }

    public function notifyCharacteristicTargetPosition()
    {
        return [
            $this->data['VariableID']
        ];
    }

    public function readCharacteristicTargetPosition()
    {
        return $this->readCharacteristicCurrentPosition();
    }

    public function writeCharacteristicTargetPosition($value)
    {
        if ($value > 0) {
            return self::setDevice($this->data['VariableID'], 0 /* Open */);
        } else {
            return self::setDevice($this->data['VariableID'], 4 /* Close */);
        }
    }

    public function notifyCharacteristicCurrentPosition()
    {
        return [
            $this->data['VariableID']
        ];
    }

    public function readCharacteristicCurrentPosition()
    {
        switch (GetValue($this->data['VariableID'])) {
            case 0: /* Open */
                return 100;
            case 2: /* Stop */
                return 50;
            case 4: /* Close */
                return 0;
        }

        return 50; /* Undefined. Return something... */
    }

    public function notifyCharacteristicPositionState()
    {
        return [];
    }

    public function readCharacteristicPositionState()
    {
        return HAPCharacteristicPositionState::Stopped;
    }

    public function writeCharacteristicHoldPosition($value)
    {
        if ($value) {
            return self::setDevice($this->data['VariableID'], 2 /* Stop */);
        }
    }
}

class HAPAccessoryConfigurationWindowCoveringUpDown
{
    use HelperShutterDevice;

    public static function getPosition()
    {
        return 10;
    }

    public static function getCaption()
    {
        return 'Window Covering (Up/Down)';
    }

    public static function getColumns()
    {
        return [
            [
                'caption' => 'VariableID',
                'name'    => 'VariableID',
                'width'   => '250px',
                'add'     => 0,
                'edit'    => [
                    'type' => 'SelectVariable'
                ]
            ]
        ];
    }

    public static function getObjectIDs($data)
    {
        return [
            $data['VariableID'],
        ];
    }

    public static function getStatus($data)
    {
        return self::getShutterCompatibility($data['VariableID']);

    }

    public static function getTranslations()
    {
        return [
            'de' => [
                'Window Covering (Up/Down)'          => 'Rollladen/Jalousie (Hoch/Runter)',
                'VariableID'                         => 'VariablenID',
                'Variable missing'                   => 'Variable fehlt',
                'Integer required'                   => 'Integer benötigt',
                'Profile required'                   => 'Profil benötigt',
                'Unsupported Profile'                => 'Falsches Profil',
                'OK'                                 => 'OK'
            ]
        ];
    }
}

HomeKitManager::registerAccessory('WindowCoveringUpDown');
