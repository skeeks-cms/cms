<?php
namespace skeeks\cms\models;

/**
 * A one-time link «Войти как пользователь» (components\Impersonation).
 * Only the sha256 of the token is stored; the token itself is shown once.
 * High-write security record: deliberately no CMS activity/cache behaviors.
 *
 * @property int         $id
 * @property string      $token_hash
 * @property int         $admin_user_id
 * @property int         $target_user_id
 * @property int         $created_at
 * @property int         $expires_at
 * @property string|null $created_ip
 * @property int|null    $used_at
 * @property string|null $used_ip
 * @property int|null    $cms_user_session_id
 *
 * @property CmsUser     $adminUser
 * @property CmsUser     $targetUser
 */
class CmsUserImpersonation extends \yii\db\ActiveRecord
{
    public static function tableName() { return '{{%cms_user_impersonation}}'; }

    public function getAdminUser() { return $this->hasOne(CmsUser::class, ['id' => 'admin_user_id']); }

    public function getTargetUser() { return $this->hasOne(CmsUser::class, ['id' => 'target_user_id']); }
}
