<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractType;

/**
 * The registered providers of the data of a kind of contracts
 * (`Skeeks::$contractDataProviders`: code => class name or Yii object config
 * of a ContractDataProviderInterface). Registrations of several packages merge.
 */
class ContractDataProviders
{
    /** @var ContractDataProviderInterface[] */
    private static $_instances = [];

    /** @return array code => config */
    public static function configs(): array
    {
        $skeeks = \Yii::$app->has('skeeks') ? \Yii::$app->skeeks : null;

        return $skeeks && isset($skeeks->contractDataProviders) && is_array($skeeks->contractDataProviders) ? $skeeks->contractDataProviders : [];
    }

    /** The provider of a code; null for an empty or an unknown code (a provider of a removed package). */
    public static function get(?string $code): ?ContractDataProviderInterface
    {
        $code = trim((string)$code);
        $configs = self::configs();
        if ($code === '' || !isset($configs[$code])) {
            return null;
        }
        if (!isset(self::$_instances[$code])) {
            $provider = \Yii::createObject($configs[$code]);
            if (!$provider instanceof ContractDataProviderInterface) {
                throw new \yii\base\InvalidConfigException('Skeeks::$contractDataProviders['.$code.'] must be a '.ContractDataProviderInterface::class.'.');
            }
            self::$_instances[$code] = $provider;
        }

        return self::$_instances[$code];
    }

    /** The provider of the kind of a contract. */
    public static function ofContract(CmsContract $contract): ?ContractDataProviderInterface
    {
        return self::ofType($contract->contractType);
    }

    public static function ofType(?CmsContractType $type): ?ContractDataProviderInterface
    {
        return $type && $type->hasAttribute('data_provider') ? self::get($type->data_provider) : null;
    }

    /** @return array code => name, for the select of a kind of contracts */
    public static function options(): array
    {
        $options = [];
        foreach (array_keys(self::configs()) as $code) {
            if ($provider = self::get((string)$code)) {
                $options[(string)$code] = $provider->name();
            }
        }

        return $options;
    }

    /** Forget the created providers (a test that changes the registrations). */
    public static function reset(): void
    {
        self::$_instances = [];
    }
}
