<?php

namespace skeeks\cms\models;

use http\Exception\InvalidArgumentException;
use skeeks\cms\base\ActiveRecord;
use skeeks\cms\helpers\StringHelper;
use skeeks\cms\models\behaviors\HasStorageFile;
use skeeks\cms\models\queries\CmsContractorQuery;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\validators\PhoneValidator;
use skeeks\yii2\dadataClient\models\PartyModel;
use yii\helpers\ArrayHelper;
use yii\validators\EmailValidator;
/**
 * This is the model class for table "cms_contractor".
 *
 * @property int                 $id
 * @property int|null            $created_by
 * @property int|null            $updated_by
 * @property int|null            $created_at
 * @property int|null            $updated_at
 * @property int                 $cms_site_id
 * @property string              $contractor_type Тип контрагента (Ип, Юр, Физ лицо)
 * @property string|null         $name Название
 * @property string|null         $full_name Полное название
 * @property string|null         $international_name Интернациональное название
 * @property string|null         $first_name
 * @property string|null         $last_name
 * @property string|null         $patronymic
 * @property string              $inn ИНН
 * @property string|null         $ogrn ОГРН
 * @property string|null         $registration_date Дата государственной регистрации
 * @property string|null         $kpp КПП
 * @property string|null         $okpo ОКПО
 * @property string|null         $address Адрес организации
 * @property string|null         $mailing_address Почтовый адрес (для отправки писем)
 * @property string|null         $mailing_postcode Почтовый индекс
 * @property string|null         $delivery_address Адрес доставки (адрес грузополучателя в документах)
 * @property int|null            $cms_image_id Фото
 * @property int|null            $stamp_id Печать
 * @property int|null            $director_signature_id Подпись директора
 * @property int|null            $signature_accountant_id Подпись гл. бухгалтера
 * @property int                 $is_our Это наш контрагент?
 * @property string              $description Описание
 * @property string              $phone Телефон
 * @property string              $email Email
 * @property string|null         $edo_operator
 * @property string|null         $signer_name
 * @property string|null         $signer_name_genitive
 * @property string|null         $signer_position
 * @property string|null         $signer_position_genitive
 * @property string|null         $signer_basis
 * @property string|null         $signer_gender
 * @property string|null         $doc_emails
 *
 * @property string              $asShortText
 *
 * @property CmsStorageFile      $cmsImage
 * @property CmsSite             $cmsSite
 * @property CmsStorageFile      $directorSignature
 * @property CmsStorageFile      $signatureAccountant
 * @property CmsStorageFile      $stamp
 * @property CmsCompany[]        $companies
 * @property CmsUser[]           $users
 * @property CmsContractorBank[] $banks
 *
 * @property ShopBill[]          $receiverBills
 * @property ShopBill[]          $senderBills
 */
class CmsContractor extends ActiveRecord
{

    const TYPE_LEGAL = 'legal';

    const TYPE_INDIVIDUAL = 'individual';
    const TYPE_SELFEMPLOYED = 'selfemployed';
    const TYPE_HUMAN = 'human';

    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'cms_contractor';
    }

    public function behaviors()
    {
        return ArrayHelper::merge(parent::behaviors(), [
            HasStorageFile::class => [
                'class'  => HasStorageFile::class,
                'fields' => [
                    'cms_image_id',
                    'stamp_id',
                    'director_signature_id',
                    'signature_accountant_id',
                ],
            ],
            /*HasJsonFieldsBehavior::class => [
                'class'  => HasJsonFieldsBehavior::class,
                'fields' => [
                    'dadata',
                ],
            ],*/
        ]);
    }


    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        $rules = array_merge(parent::rules(), [
            [['created_by', 'updated_by', 'created_at', 'updated_at', 'cms_site_id', 'is_our'], 'integer'],
            [['contractor_type'], 'required'],
            [
                ['description', 'contractor_type', 'name', 'full_name', 'international_name', 'first_name', 'last_name', 'patronymic', 'inn', 'ogrn', 'kpp', 'okpo', 'address', 'mailing_address', 'mailing_postcode'],
                'string',
                'max' => 255,
            ],


            [['cms_image_id'], 'safe'],
            [['stamp_id'], 'safe'],
            [['director_signature_id'], 'safe'],
            [['signature_accountant_id'], 'safe'],

            /*[
                [
                    'inn',
                    'ogrn',
                    'kpp',
                    'okpo',
                ],
                "filter",
                'filter' => 'trim',
            ],*/

            [
                'cms_site_id',
                'default',
                'value' => function () {
                    if (\Yii::$app->skeeks->site) {
                        return \Yii::$app->skeeks->site->id;
                    }
                },
            ],

            [
                [
                    'name',
                    'international_name',
                    'full_name',
                    'first_name',
                    'last_name',
                    'patronymic',
                    'description',
                    'inn',
                ],
                'default',
                'value' => null,
            ],
            
            [['cms_site_id', 'inn'], 'unique', 'when' => function() {
                return $this->inn;
            }, 'targetAttribute' => ['cms_site_id', 'inn'], 'message' => 'Этот ИНН уже используется'],
            
            [['inn'], 'unique', 'when' => function() {
                return $this->inn;
            }, 'targetAttribute' => ['inn'], 'message' => 'Этот ИНН уже используется'],

            


            [
                ['inn'],
                'required',
                'when' => function () {
                    return (bool)(in_array($this->contractor_type, [self::TYPE_INDIVIDUAL, self::TYPE_SELFEMPLOYED, self::TYPE_LEGAL]));
                },
            ],

            [
                ['name'],
                'required',
                'when' => function () {
                    return (bool)(in_array($this->contractor_type, [self::TYPE_LEGAL]));
                },
            ],

            [
                ['first_name'],
                'required',
                'when' => function () {
                    return (bool)(!in_array($this->contractor_type, [self::TYPE_LEGAL]));
                },
            ],

            [
                ['name'],
                function () {
                    if (!in_array($this->contractor_type, [self::TYPE_LEGAL])) {
                        $this->name = null;
                    }
                },
            ],

            [
                ['first_name', 'last_name', 'patronymic'],
                function () {
                    if (in_array($this->contractor_type, [self::TYPE_LEGAL])) {
                        $this->first_name = null;
                        $this->last_name = null;
                        $this->patronymic = null;
                    }
                },
            ],


            [['phone'], 'string', 'max' => 64],
            [['phone'], PhoneValidator::class],
            //[['phone'], "filter", 'filter' => 'trim'],
            [
                ['phone'],
                "filter",
                'filter' => function ($value) {
                    return StringHelper::strtolower($value);
                },
            ],

            [['email'], 'string', 'max' => 64],
            [['email'], EmailValidator::class],
            //[['email'], "filter", 'filter' => 'trim'],

            [
                ['email'],
                "filter",
                'filter' => function ($value) {
                    return StringHelper::strtolower($value);
                },
            ],

        ]);

        if ($this->hasAttribute('registration_date')) {
            $rules[] = [['registration_date'], 'date', 'format' => 'php:Y-m-d'];
            $rules[] = [['registration_date'], 'default', 'value' => null];
        }

        // The ЭДО operator of our requisites: a code of the common list (the column comes with a later migration).
        if ($this->hasAttribute('edo_operator')) {
            // Only of our requisites: the operator of a client's requisites belongs to the integration stage.
            $rules[] = [['edo_operator'], 'filter', 'filter' => fn($value) => $this->is_our ? $value : null];
            $rules[] = [['edo_operator'], 'default', 'value' => null];
            $rules[] = [['edo_operator'], 'in', 'range' => array_keys(\skeeks\cms\edo\EdoOperators::names())];
        }

        if ($this->hasAttribute('delivery_address')) {
            $rules[] = [['delivery_address'], 'string', 'max' => 255];
            $rules[] = [['delivery_address'], 'trim'];
            $rules[] = [['delivery_address'], 'default', 'value' => null];
        }

        // The signer and the e-mails for documents (Д2-1): the columns come with a later migration — without
        // them the fields are simply not there, everything else works as before.
        if (static::hasSignerColumns()) {
            $rules[] = [static::signerAttributes(), 'trim'];
            $rules[] = [static::signerAttributes(), 'string', 'max' => 255];
            $rules[] = [static::signerAttributes(), 'default', 'value' => null];
            $rules[] = [['doc_emails'], 'validateDocEmails', 'skipOnEmpty' => false];
        }
        // The gender of the signer (Д2-2а) came with a migration of its own.
        if (static::hasSignerGenderColumn()) {
            $rules[] = [['signer_gender'], 'default', 'value' => null];
            $rules[] = [['signer_gender'], 'in', 'range' => array_keys(static::signerGenders())];
        }

        return $rules;
    }

    /** @return string[] the attributes of the signer: the name and the position in two cases, the basis */
    public static function signerAttributes(): array
    {
        return ['signer_name', 'signer_name_genitive', 'signer_position', 'signer_position_genitive', 'signer_basis'];
    }

    /** @var bool|null */
    private static $_signerColumns;

    /**
     * The columns of the signer and of the e-mails for documents are all there
     * (m261213_100000): a migration interrupted halfway is «not yet». Other
     * packages ask `hasAttribute()` of the field they read.
     */
    public static function hasSignerColumns(): bool
    {
        if (self::$_signerColumns === null) {
            $schema = static::getDb()->getTableSchema(static::tableName());
            self::$_signerColumns = $schema !== null && !array_diff(array_merge(static::signerAttributes(), ['doc_emails']), array_keys($schema->columns));
        }

        return self::$_signerColumns;
    }

    const SIGNER_GENDER_MALE = 'male';
    const SIGNER_GENDER_FEMALE = 'female';

    /** @return array the gender of a signer => label; an empty value is «не указан» */
    public static function signerGenders(): array
    {
        return [self::SIGNER_GENDER_MALE => 'Мужской', self::SIGNER_GENDER_FEMALE => 'Женский'];
    }

    /** @var bool|null */
    private static $_signerGenderColumn;

    /**
     * The gender of the signer is stored (m261213_160000, step Д2-2а): the
     * column came after the signer itself, and without it the field is simply
     * not there.
     */
    public static function hasSignerGenderColumn(): bool
    {
        if (self::$_signerGenderColumn === null) {
            $schema = static::getDb()->getTableSchema(static::tableName());
            self::$_signerGenderColumn = static::hasSignerColumns() && $schema !== null && $schema->getColumn('signer_gender') !== null;
        }

        return self::$_signerGenderColumn;
    }

    /**
     * «действующего» / «действующей» of the phrase «…, действующего на
     * основании …» by the gender of the signer; a gender that is not told
     * gives «действующего» (owner's decision 13.12.2026).
     *
     * @param string|null $gender SIGNER_GENDER_*
     */
    public static function signerActingWord($gender): string
    {
        return (string)$gender === self::SIGNER_GENDER_FEMALE ? 'действующей' : 'действующего';
    }

    /**
     * The postcode and the mailing address as one line: «141551, Московская обл, …».
     * DaData writes the whole address (the postcode first) into `mailing_address`
     * and the postcode into `mailing_postcode` as well, so an address that
     * already starts with the postcode does not get it twice.
     */
    public static function postalLine($postcode, $address): string
    {
        $postcode = trim((string)$postcode);
        $address = trim((string)$address);
        if ($postcode === '' || preg_match('/^'.preg_quote($postcode, '/').'(?!\d)/u', $address)) {
            return $address;
        }

        return $address === '' ? $postcode : $postcode.', '.$address;
    }

    /** What the signer of an organisation acts on unless the contractor says otherwise — in the genitive, as it is printed. */
    const SIGNER_BASIS_CHARTER = 'Устава';

    /** A sole proprietor signs himself: no signer is needed (and DaData fills none). */
    public function signsHimself(): bool
    {
        return $this->contractor_type !== self::TYPE_LEGAL;
    }

    /**
     * The e-mails documents are exchanged through — a list. Stored in one
     * column, an address per line; the form takes them separated by a new
     * line, a comma, a semicolon or a space.
     *
     * @return string[]
     */
    public function getDocEmailList(): array
    {
        return $this->hasAttribute('doc_emails') ? static::parseEmails($this->doc_emails) : [];
    }

    /**
     * @param string|string[]|null $value
     * @return string[] lower-cased addresses without repeats, in the order given
     */
    public static function parseEmails($value): array
    {
        $parts = is_array($value) ? $value : preg_split('/[\s,;]+/u', (string)$value);
        $emails = [];
        foreach ((array)$parts as $part) {
            $email = mb_strtolower(trim((string)$part));
            if ($email !== '') {
                $emails[$email] = $email;
            }
        }

        return array_values($emails);
    }

    /** Every address is checked, repeats are dropped, the list is stored an address per line. */
    public function validateDocEmails($attribute)
    {
        $emails = static::parseEmails($this->{$attribute});
        $validator = new EmailValidator();
        foreach ($emails as $email) {
            if (mb_strlen($email) > 255 || !$validator->validate($email)) {
                $this->addError($attribute, 'Адрес «'.$email.'» не похож на почту. Укажите адреса через запятую или по одному в строке.');

                return;
            }
        }
        $this->{$attribute} = $emails ? implode("\n", $emails) : null;
    }

    /**
     * The signer as DaData knows him: the head of an organisation and his
     * position, acting on the charter. Nothing for a sole proprietor (he signs
     * himself) and nothing in the genitive — the CRM does not decline.
     *
     * @return array signer_name, signer_position, signer_basis — only what DaData gave
     */
    public static function signerFromDadata(PartyModel $party): array
    {
        if ($party->type !== 'LEGAL') {
            return [];
        }
        // DaData gives the position (and sometimes the name) in capitals.
        $readable = static function ($value, bool $everyWord): string {
            $value = trim(preg_replace('/\s+/u', ' ', (string)$value));
            if ($value === '' || $value !== mb_strtoupper($value)) {
                return $value;
            }
            $lower = mb_strtolower($value);

            return $everyWord ? mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8') : mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1);
        };
        $name = $readable($party->getDataValue('management.name'), true);
        $position = $readable($party->getDataValue('management.post'), false);
        if ($name === '') {
            return [];
        }

        return array_filter(['signer_name' => $name, 'signer_position' => $position, 'signer_basis' => self::SIGNER_BASIS_CHARTER], static fn($value) => $value !== '');
    }

    /**
     * Fills the empty fields of the signer from DaData; a filled one is never
     * replaced — the manager may have named another signer (by a power of
     * attorney), and the basis goes with the name he gave.
     */
    public function fillSignerFromDadata(PartyModel $party): void
    {
        if (!static::hasSignerColumns()) {
            return;
        }
        $signer = static::signerFromDadata($party);
        if (!$signer) {
            return;
        }
        // The position and the basis belong to the signer: when the manager has named another person (by a power
        // of attorney), the position of the head and «Устава» are not put next to that name.
        $stored = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$this->signer_name)));
        if ($stored !== '' && $stored !== mb_strtolower($signer['signer_name'])) {
            return;
        }
        foreach ($signer as $attribute => $value) {
            if (trim((string)$this->{$attribute}) === '') {
                $this->{$attribute} = $value;
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'cms_site_id'             => 'Cms Site ID',
            'contractor_type'         => 'Тип контрагента',
            'name'                    => 'Название',
            'full_name'               => 'Полное название',
            'international_name'      => 'Интернациональное название',
            'first_name'              => 'Имя',
            'last_name'               => 'Фамилия',
            'patronymic'              => 'Отчество',
            'inn'                     => 'ИНН',
            'ogrn'                    => 'ОГРН',
            'registration_date'       => 'Дата государственной регистрации',
            'kpp'                     => 'КПП',
            'okpo'                    => 'ОКПО',
            'address'                 => 'Адрес',
            'mailing_address'         => 'Почтовый адрес',
            'mailing_postcode'        => 'Индекс',
            'delivery_address'        => 'Адрес доставки',
            'edo_operator'            => 'Оператор ЭДО',
            'signer_name'             => 'Подписант (ФИО)',
            'signer_name_genitive'    => 'Подписант в родительном падеже',
            'signer_position'         => 'Должность подписанта',
            'signer_position_genitive' => 'Должность в родительном падеже',
            'signer_basis'            => 'Действует на основании',
            'signer_gender'           => 'Род подписанта',
            'doc_emails'              => 'Почты для документов',
            'cms_image_id'            => 'Фото или логотип',
            'stamp_id'                => 'Печать',
            'director_signature_id'   => 'Подпись директора',
            'signature_accountant_id' => 'Подпись бухгалтера',
            'is_our'                  => 'Контрагент нашей компании',
            'phone'                   => 'Телефон',
            'email'                   => 'Email',
            'description'             => 'Описание',
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function attributeHints()
    {
        return array_merge(parent::attributeLabels(), [

            'stamp_id'                => 'Используется при формировании счетов',
            'director_signature_id'   => 'Используется при формировании счетов',
            'signature_accountant_id' => 'Используется при формировании счетов',
            'edo_operator'            => 'Через какого оператора ЭДО мы работаем с этими реквизитами. Подставляется при отметке отправки договора через ЭДО.',
            'delivery_address'        => 'Подставляется адресом грузополучателя в УПД, накладную и счёт-фактуру. Если не заполнен — юридический адрес.',
            'signer_name'             => 'Кто подписывает договоры: «Иванов Иван Иванович».',
            'signer_name_genitive'    => 'Как в договоре после слов «в лице»: «Иванова Ивана Ивановича». CRM падежи не склоняет — впишите сами.',
            'signer_position'         => '«Генеральный директор».',
            'signer_position_genitive' => 'Как в договоре после слов «в лице»: «генерального директора».',
            'signer_basis'            => 'В родительном падеже, как в договоре после слов «действующего на основании»: «Устава», «доверенности № 5 от 01.02.2026».',
            'signer_gender'           => 'От него зависит слово в договоре: «действующего» или «действующей на основании…». Не указан — «действующего».',
            'doc_emails'              => 'На эти адреса отправляются договоры и документы. Несколько — через запятую или по одному в строке.',
        ]);
    }


    /**
     * @return array
     */
    static public function optionsForType()
    {
        return [
            self::TYPE_LEGAL        => 'Компания',
            self::TYPE_INDIVIDUAL   => 'ИП',
            self::TYPE_SELFEMPLOYED => 'Самозанятый',
            self::TYPE_HUMAN        => 'Физическое лицо',
            //self::TYPE_INDIVIDUAL => 'Физическое лицо',
        ];
    }

    public function asText()
    {
        //$parent = parent::asText();

        $parent = '';

        if (in_array($this->contractor_type, [
            self::TYPE_INDIVIDUAL,
            self::TYPE_SELFEMPLOYED,
            self::TYPE_HUMAN,
        ])) {
            $parent .= $this->typeAsText." ";
        }

        if (!in_array($this->contractor_type, [self::TYPE_LEGAL])) {
            $parent .= implode(" ", [
                $this->last_name,
                $this->first_name,
            ]);
        } else {
            $parent .= $this->name;
        }

        if ($this->international_name) {
            $parent .= " / ".$this->international_name;
        }

        //return "#" . $this->id . " " . $parent;
        return $parent;
    }

    /**
     * @return string
     */
    public function getTypeAsText()
    {
        return (string)ArrayHelper::getValue(self::optionsForType(), $this->contractor_type);
    }

    /**
     * Gets query for [[CmsImage]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getCmsImage()
    {
        return $this->hasOne(CmsStorageFile::className(), ['id' => 'cms_image_id']);
    }

    /**
     * Gets query for [[CmsSite]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getCmsSite()
    {
        return $this->hasOne(CmsSite::className(), ['id' => 'cms_site_id']);
    }


    /**
     * Gets query for [[DirectorSignature]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getDirectorSignature()
    {
        return $this->hasOne(CmsStorageFile::className(), ['id' => 'director_signature_id']);
    }

    /**
     * Gets query for [[SignatureAccountant]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getSignatureAccountant()
    {
        return $this->hasOne(CmsStorageFile::className(), ['id' => 'signature_accountant_id']);
    }

    /**
     * Gets query for [[Stamp]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getStamp()
    {
        return $this->hasOne(CmsStorageFile::className(), ['id' => 'stamp_id']);
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContractorMap()
    {
        return $this->hasMany(CmsContractorMap::class, ['cms_contractor_id' => 'id'])
            ->from(['cmsContractorMap' => CmsContractorMap::tableName()]);
    }

    /**
     * @return \yii\db\ActiveQuery|CrmContractorQuery
     */
    /*public function getCmsUsers()
    {
        return $this->hasMany(CrmContractor::class, ['id' => 'crm_child_contractor_id'])->via('crmContractorMapCompanies');
    }*/


    /**
     * {@inheritdoc}
     * @return CmsContractorQuery the active query used by this AR class.
     */
    public static function find()
    {
        return new CmsContractorQuery(get_called_class());
    }


    /**
     * @param PartyModel $party
     * @param bool $skipEmpty Do not replace existing values with empty DaData values.
     * @return $this
     */
    public function setAttributesFromDadata(PartyModel $party, $skipEmpty = false)
    {
        $setValue = function ($attribute, $value) use ($skipEmpty) {
            if ($skipEmpty && trim((string)$value) === '') {
                return;
            }

            $this->{$attribute} = $value;
        };

        $setValue('name', $party->unrestricted_value);
        $setValue('full_name', $party->unrestricted_value);
        $setValue('kpp', $party->kpp);
        $setValue('ogrn', $party->ogrn);
        $registrationDate = $party->getDataValue("state.registration_date");
        if ($registrationDate) {
            if (is_numeric($registrationDate)) {
                $registrationTimestamp = (int)$registrationDate;
                if ($registrationTimestamp > 20000000000) {
                    $registrationTimestamp = (int)floor($registrationTimestamp / 1000);
                }
            } else {
                $registrationTimestamp = strtotime((string)$registrationDate);
            }
            if ($registrationTimestamp && $this->hasAttribute('registration_date')) {
                $setValue('registration_date', date('Y-m-d', $registrationTimestamp));
            }
        }
        $setValue('okpo', $party->getDataValue("okpo"));
        $setValue('address', (string)$party->address);
        $setValue('mailing_address', (string)$party->address);
        $setValue('mailing_postcode', $party->getDataValue("address.data.postal_code"));
        $setValue('inn', $party->inn);
        //$this->dadata = $party->toArray();

        if ($party->type == "LEGAL") {
            $this->contractor_type = self::TYPE_LEGAL;
        } elseif ($party->type == "INDIVIDUAL") {
            $this->contractor_type = self::TYPE_INDIVIDUAL;

            $fio = array_pad(preg_split('/\s+/u', trim((string)$party->name->full), 3), 3, '');
            $setValue('last_name', $fio[0]);
            $setValue('first_name', $fio[1]);
            $setValue('patronymic', $fio[2]);

        } else {
            throw new InvalidArgumentException("Тип {$party->type} не предусмотрен");
        }

        // The signer (Д2-1): only empty fields, at the creation and at «актуализировать» alike.
        $this->fillSignerFromDadata($party);

        return $this;
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsCompany2contractors()
    {
        return $this->hasMany(CmsCompany2contractor::class, ['cms_contractor_id' => 'id'])
            ->from(['cmsCompany2contractors' => CmsCompany2contractor::tableName()]);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCompanies()
    {
        return $this->hasMany(CmsCompany::class, ['id' => 'cms_company_id'])
            ->via('cmsCompany2contractors');;
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getBanks()
    {
        return $this->hasMany(CmsContractorBank::class, ['cms_contractor_id' => 'id'])->orderBy(['sort' => SORT_ASC]);
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getUsers()
    {
        return $this->hasMany(CmsUser::class, ['id' => 'cms_user_id'])
            ->via('cmsContractorMap');;
    }

    /**
     * @return null|string
     */
    public function getAsShortText()
    {
        $parent = "";


        if (!in_array($this->contractor_type, [self::TYPE_LEGAL])) {
            $parent = implode(" ", [
                $this->last_name,
                $this->first_name,
                $this->patronymic,
            ]);

            if ($this->contractor_type == self::TYPE_INDIVIDUAL) {
                $parent = "ИП ".$parent;
            }
            if ($this->contractor_type == self::TYPE_SELFEMPLOYED) {
                $parent = "Самозанятый ".$parent;
            }

        } else {
            $parent = $this->name;
        }

        return $parent;
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getSenderBills()
    {
        return $this->hasMany(ShopBill::class, ['sender_contractor_id' => 'id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getReceiverBills()
    {
        return $this->hasMany(ShopBill::class, ['receiver_contractor_id' => 'id']);
    }
}
