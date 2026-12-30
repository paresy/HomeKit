<?php

declare(strict_types=1);

class HAPAccessoryAirQualitySensor extends HAPAccessoryBase
{
    public function __construct($data)
    {
        parent::__construct(
            $data,
            [
                new HAPServiceAccessoryInformation(),
                new HAPServiceAirQualitySensor()
            ]
        );
    }

    public function notifyCharacteristicAirQuality()
    {
        return [
            $this->data['VariableID']
        ];
    }

    public function readCharacteristicAirQuality()
    {
        return GetValue($this->data['VariableID']);
    }
}

class HAPAccessoryConfigurationAirQualitySensor
{
    public static function getPosition()
    {
        return 10;
    }

    public static function getCaption()
    {
        return 'Air Quality Sensor';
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

        if ($targetVariable['VariableType'] != 1 /* Integer */) {
            return 'Integer required';
        }

        return 'OK';
    }

    public static function getTranslations()
    {
        return [
            'de' => [
                'Air Quality Sensor'        => 'Luftgütesensor',
                'VariableID'                => 'VariablenID',
                'Variable missing'          => 'Variable fehlt',
                'Integer required'          => 'Integer benötigt',
                'OK'                        => 'OK'
            ]
        ];
    }
}

HomeKitManager::registerAccessory('AirQualitySensor');
