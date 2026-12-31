<?php

declare(strict_types=1);

class HAPAccessoryTemperatureSensor extends HAPAccessoryBase
{
    public function __construct($data)
    {
        parent::__construct(
            $data,
            [
                new HAPServiceAccessoryInformation(),
                new HAPServiceTemperatureSensor()
            ]
        );
    }

    public function notifyCharacteristicCurrentTemperature()
    {
        return [
            $this->data['VariableID']
        ];
    }

    public function readCharacteristicCurrentTemperature()
    {
        return GetValue($this->data['VariableID']);
    }
}

class HAPAccessoryConfigurationTemperatureSensor
{
    public static function getPosition()
    {
        return 10;
    }

    public static function getCaption()
    {
        return 'Temperature Sensor';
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
        if (!IPS_VariableExists($data['VariableID'])) {
            return 'Variable missing';
        }

        $targetVariable = IPS_GetVariable($data['VariableID']);

        if ($targetVariable['VariableType'] != 1 /* Integer */ && $targetVariable['VariableType'] != 2 /* Float */) {
            return 'Integer/Float required';
        }

        return 'OK';
    }

    public static function getTranslations()
    {
        return [
            'de' => [
                'Temperature Sensor'        => 'Temperatursensor',
                'VariableID'                => 'VariablenID',
                'Variable missing'          => 'Variable fehlt',
                'Integer/Float required'    => 'Integer/Float benötigt',
                'OK'                        => 'OK'
            ]
        ];
    }
}

HomeKitManager::registerAccessory('TemperatureSensor');
