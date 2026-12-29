<?php

namespace skeeks\cms\components\storage;

use yii\base\UserException;

/** Refusal to store a file that a web server may execute. */
final class UnsafeUploadExtension extends UserException
{
    public const MESSAGE = 'Загрузка файлов с таким расширением запрещена.';

    /**
     * Only types executed by web servers are refused: project-specific formats stay allowed.
     *
     * @return string extension for the stored file; empty for a tail that is not an extension ("Смета 12.05 итог")
     * @throws self
     */
    public static function check($extension): string
    {
        $extension = (string) $extension;
        if (!preg_match('/\A[a-z0-9][a-z0-9_+-]*\z/i', $extension)) {
            return '';
        }

        if (preg_match('/\A(?:php|pht|phar|asp|jsp)/i', $extension)
            || in_array(strtolower($extension), [
                'cgi', 'fcgi', 'pl', 'py', 'rb', 'sh', 'shtml', 'shtm', 'stm', 'cfm', 'cfc', 'ashx', 'asmx',
            ], true)
        ) {
            throw new self(self::MESSAGE);
        }

        return $extension;
    }
}
