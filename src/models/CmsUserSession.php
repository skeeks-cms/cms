<?php
namespace skeeks\cms\models;

/**
 * High-write security record: deliberately no CMS activity/cache behaviors.
 *
 * @property int $id
 * @property string $realm
 * @property int $cms_user_id
 * @property string $secret_hash
 * @property string $auth_key_hash
 * @property string $label
 * @property int $created_at
 * @property int $last_seen_at
 * @property int $expires_at
 * @property int $absolute_expires_at
 * @property int $idle_timeout
 * @property int|null $revoked_at
 * @property int|null $impersonator_id
 */
class CmsUserSession extends \yii\db\ActiveRecord
{
    public static function tableName() { return '{{%cms_user_session}}'; }
    public function fields()
    {
        return ['id', 'label', 'created_at', 'last_seen_at', 'expires_at', 'revoked_at'];
    }
}
