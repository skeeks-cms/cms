<?php

namespace skeeks\cms\validators;

use yii\base\InvalidConfigException;
use yii\validators\Validator;

/** Template names from CMS settings. Only the application's view namespace is trusted. */
final class ViewNameValidator extends Validator
{
    private const MESSAGE = 'Укажите имя шаблона или путь внутри папки шаблонов. Допустимо только расширение .php.';

    public function isEmpty($value)
    {
        return $value === '' || $value === null;
    }

    private static function accepts($value): bool
    {
        return is_string($value)
            && preg_match('~\A(?:@app/views/)?[\p{L}\p{N}_-]+(?:/[\p{L}\p{N}_-]+)*(?:\.php)?\z~u', $value) === 1;
    }

    public static function isSettingsName($value): bool
    {
        return self::accepts($value);
    }

    protected function validateValue($value)
    {
        return self::accepts($value) ? null : [self::MESSAGE, []];
    }

    /** Check stored settings again, including fallback names derived from codes. */
    public static function forRender($value): string
    {
        if (!self::accepts($value)) {
            throw new InvalidConfigException(self::MESSAGE);
        }

        return substr($value, -4) === '.php' ? $value : $value . '.php';
    }

    /**
     * Template assigned by PHP code: additionally allows another alias, e.g. a package's own views.
     * Paths under @app keep the settings rule, because themes append setting values to them.
     */
    public static function forCode($value): string
    {
        if (is_string($value)
            && preg_match('~\A@(?!app/)[\p{L}\p{N}_-]+(?:/[\p{L}\p{N}_-]+)+(?:\.php)?\z~u', $value) === 1) {
            return substr($value, -4) === '.php' ? $value : $value . '.php';
        }

        return self::forRender($value);
    }
}
