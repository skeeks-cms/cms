<?php
/**
 * AuthController
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010-2014 SkeekS (Sx)
 * @date 05.11.2014
 * @since 1.0.0
 */

namespace skeeks\cms\controllers;


use skeeks\cms\actions\LogoutAction;
use skeeks\cms\auth\AuthCodeGuard;
use skeeks\cms\base\Controller;
use skeeks\cms\helpers\AjaxRequestResponse;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\helpers\UrlHelper;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\CmsUserEmail;
use skeeks\cms\models\CmsUserPhone;
use skeeks\cms\models\forms\LoginFormUsernameOrEmail;
use skeeks\cms\models\forms\PasswordResetRequestFormEmailOrLogin;
use skeeks\cms\models\forms\SignupForm;
use skeeks\cms\models\UserAuthClient;
use skeeks\cms\modules\admin\controllers\helpers\ActionManager;
use skeeks\cms\modules\admin\filters\AccessControl;
use skeeks\cms\validators\PhoneValidator;
use Yii;
use yii\base\DynamicModel;
use yii\base\Exception;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use yii\web\Response;

/**
 * Class AuthController
 * @package skeeks\cms\modules\admin\controllers
 */
class AuthController extends Controller
{
    public $defaultAction = 'login';

    public function behaviors()
    {
        return [
            'access' => [
                'class' => \yii\filters\AccessControl::className(),
                'only'  => ['logout'],
                'rules' => [
                    [
                        'actions' => ['logout'],
                        'allow'   => true,
                        'roles'   => ['@'],
                    ],
                ],
            ],

            'verbs' => [
                'class'   => VerbFilter::className(),
                'actions' => [
                    'logout' => ['post'],
                    'auth-by-callcheck-phone-password' => ['post'],
                    'auth-by-phone' => ['post'],
                    'auth-by-callcheck-phone' => ['post'],
                    'auth-by-phone-password' => ['post'],
                    'auth-by-phone-sms-code' => ['post'],
                    'auth-by-callcheck-phone-code' => ['post'],
                    'auth-by-email-code' => ['post'],
                    'generate-phone-code' => ['post'],
                    'generate-callcheck-phone-code' => ['post'],
                    'generate-email-code' => ['post'],
                    'generate-email-code' => ['post'],
                ],
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    public function actions()
    {
        return [

            'logout' => [
                'class' => LogoutAction::className(),
            ],
        ];
    }


    /**
     * Восстановлеине пароля
     * @return string|Response
     */
    public function actionForget()
    {
        $rr = new RequestResponse();
        $model = new PasswordResetRequestFormEmailOrLogin();
        //Не админка
        $model->isAdmin = false;

        //Запрос на валидацию ajax формы
        if ($rr->isRequestOnValidateAjaxForm()) {
            return $rr->ajaxValidateForm($model);
        }
        //Запрос ajax post
        if ($rr->isRequestAjaxPost()) {
            if ($model->load(\Yii::$app->request->post()) && $model->sendEmail()) {
                $rr->success = true;
                $rr->message = 'Проверьте ваш email, дальнейшие инструкции мы отправили туда';
            } else {
                $rr->message = 'Не удалось выполнить запрос на восстановление пароля';
            }

            return $rr;

        } else {
            if (\Yii::$app->request->isPost) {
                if ($model->load(\Yii::$app->request->post()) && $model->sendEmail()) {
                    if ($ref = UrlHelper::getCurrent()->getRef()) {
                        return $this->redirect($ref);
                    } else {
                        return $this->goBack();
                    }
                }
            }
        }

        return $this->render('forget', [
            'model' => $model,
        ]);
    }

    public function actionLogin()
    {
        if (!\Yii::$app->user->isGuest) {
            return $this->goHome();
        }
        
        \Yii::$app->view->title = "Авторизация";

        $rr = new RequestResponse();

        $model = new LoginFormUsernameOrEmail();

        //Запрос на валидацию ajax формы
        if ($rr->isRequestOnValidateAjaxForm()) {
            return $rr->ajaxValidateForm($model);
        }
        //Запрос ajax post
        if ($rr->isRequestAjaxPost()) {
            if ($model->load(\Yii::$app->request->post()) && $model->login()) {
                $rr->success = true;
                $rr->message = 'Авторизация прошла успешно';

                if ($ref = UrlHelper::getCurrent()->getRef()) {
                    $rr->redirect = $ref;
                } else {
                    $rr->redirect = Yii::$app->getUser()->getReturnUrl();;
                }
            } else {
                $rr->message = 'Не удалось авторизоваться';
            }

            return $rr;

        } else {
            if (\Yii::$app->request->isPost) {
                if ($model->load(\Yii::$app->request->post()) && $model->login()) {
                    if ($ref = UrlHelper::getCurrent()->getRef()) {
                        return $this->redirect($ref);
                    } else {
                        return $this->goBack();
                    }

                }
            }
        }

        return $this->render('login', [
            'model' => $model,
        ]);
    }

    /**
     * Восстановлеине пароля
     * @return string|Response
     */
    public function actionRegister()
    {
        if (!\Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $rr = new RequestResponse();
        $model = new SignupForm();

        $model->scenario = SignupForm::SCENARION_FULLINFO;

        //Запрос на валидацию ajax формы
        if ($rr->isRequestOnValidateAjaxForm()) {
            return $rr->ajaxValidateForm($model);
        }
        //Запрос ajax post
        if ($rr->isRequestAjaxPost()) {
            if ($model->load(\Yii::$app->request->post()) && $registeredUser = $model->signup()) {
                $rr->success = true;
                $rr->message = 'Вы успешно зарегистрированны';

                \Yii::$app->user->login($registeredUser, 0);

                return $this->redirect($registeredUser->getPageUrl());

            } else {
                $rr->message = 'Не удалось зарегистрироваться';
            }

            return $rr;

        } else {
            if (\Yii::$app->request->isPost) {
                if ($model->load(\Yii::$app->request->post()) && $model->sendEmail()) {
                    if ($ref = UrlHelper::getCurrent()->getRef()) {
                        return $this->redirect($ref);
                    } else {
                        return $this->goBack();
                    }
                }
            }
        }

        return $this->render('register', [
            'model' => $model,
        ]);
    }

    /**
     * Восстановлеине пароля
     * @return string|Response
     */
    public function actionRegisterByEmail()
    {
        if (!\Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $rr = new RequestResponse();
        $model = new SignupForm();

        $model->scenario = SignupForm::SCENARION_ONLYEMAIL;


        //Запрос на валидацию ajax формы
        if ($rr->isRequestOnValidateAjaxForm()) {
            return $rr->ajaxValidateForm($model);
        }
        //Запрос ajax post
        if ($rr->isRequestAjaxPost()) {

            if ($model->load(\Yii::$app->request->post()) && $model->validate()) {


                $t = \Yii::$app->db->beginTransaction();

                try {

                    $registeredUser = $model->signup();
                    if ($registeredUser) {

                        $t->commit();

                        $rr->success = true;
                        $rr->message = 'Для дальнейших действий, проверьте вашу почту.';

                        return $rr;

                    } else {
                        $rr->success = false;
                        $rr->message = 'Не удалось зарегистрироваться';
                    }

                } catch (\Exception $e) {
                    $t->rollBack();
                    throw $e;
                }
            } else {
                $rr->success = false;
                $rr->message = 'Не удалось зарегистрироваться';
            }

            return $rr;

        }

        return $this->render('register', [
            'model' => $model,
        ]);
    }

    public function actionResetPassword()
    {
        $rr = new RequestResponse();
        $token = \Yii::$app->request->get('token');

        if (!$token) {
            return $this->goHome();
        }

        $className = \Yii::$app->user->identityClass;
        $user = $className::findByPasswordResetToken($token);

        if ($user) {
            $password = \Yii::$app->getSecurity()->generateRandomString(10);

            $user->setPassword($password);
            $user->generatePasswordResetToken();

            if ($user->save(false)) {

                \Yii::$app->mailer->view->theme->pathMap = ArrayHelper::merge(\Yii::$app->mailer->view->theme->pathMap,
                    [
                        '@app/mail' =>
                            [
                                '@skeeks/cms/mail-templates',
                            ],
                    ]);

                \Yii::$app->mailer->compose('@app/mail/new-password', [
                    'user'     => $user,
                    'password' => $password,
                ])
                    ->setFrom([\Yii::$app->cms->adminEmail => \Yii::$app->cms->appName])
                    ->setTo($user->email)
                    ->setSubject('Новый пароль для '.\Yii::$app->cms->appName)
                    ->send();

                $rr->success = true;
                $rr->message = 'Новый пароль отправлен на ваш e-mail';
            }
        } else {
            $rr->message = 'Ошибка, скорее всего данная ссылка уже устарела';
        }

        return $this->render('reset-password', $rr);
    }


    /**
     * @return string|Response
     */
    public function actionApproveEmail()
    {
        $rr = new RequestResponse();
        $token = \Yii::$app->request->get('token');

        /*if (!$token) {
            return $this->goHome();
        }*/

        $model = new DynamicModel(['code']);
        $model->addRule('code', 'required');

        if ($token) {
            /**
             * @var $cmsUserEmail CmsUserEmail
             */
            $cmsUserEmail = CmsUserEmail::find()->cmsSite()->where(['approved_key' => $token])->one();

            if ($cmsUserEmail) {
                $cmsUserEmail->is_approved = 1;
                $cmsUserEmail->approved_key_at = null;
                $cmsUserEmail->approved_key = null;


                if ($cmsUserEmail->save()) {

                    /*if ($cmsUserEmail->cmsUser->email == $cmsUserEmail->value) {
                        $user = $cmsUserEmail->cmsUser;
                        $user->email_is_approved = 1;
                        if (!$user->save()) {
                            print_r($user->errors);
                            die;
                        }
                    }*/

                    \Yii::$app->user->login($cmsUserEmail->cmsUser);
                    return $this->redirect(Yii::$app->getUser()->getReturnUrl());

                    $rr->success = true;
                    $rr->message = 'Поздравляем! Ваш e-mail успешно подтвержден и теперь вы можете авторизоваться на сайте.';

                } else {
                    $rr->success = false;
                    $rr->message = 'Проверочный код некорреткный.';
                }


            } else {
                $rr->message = 'Проверочный код некорреткный.';
            }
        } else {
            $rr->message = 'На Ваш электронный адрес отправлено письмо с проверочным кодом.';
        }


        return $this->render('approve-email', ArrayHelper::merge((array)$rr, [
            'model' => $model,
        ]));
    }


    /**
     * Авторизация пользователя через телефон
     *
     * @return array
     */
    public function actionAuthByPhone()
    {
        $rr = new RequestResponse();

        //Запрос ajax post
        if ($rr->isRequestAjaxPost() && \Yii::$app->user->isGuest) {

            try {

                $model = new DynamicModel();
                $model->defineAttribute("phone", \Yii::$app->request->post('phone'));
                $model->addRule("phone", "required");
                $model->addRule("phone", PhoneValidator::class);

                if (!$model->validate()) {
                    throw new Exception("Некорректный номер телефона");
                }

                $proofKey = $this->getAuthCodeGuard()->requireProof(AuthCodeGuard::CHANNEL_SMS, \Yii::$app->request);
                $this->getAuthCodeGuard()->start(AuthCodeGuard::CHANNEL_SMS, $model->phone);

                $rr->success = true;
                $rr->message = '';

                if ($user = CmsUser::find()->cmsSite()->phone($model->phone)->one()) {
                    //Если пользователь существует
                    //Нужно предложить ему авторизоваться с его паролем

                    $rr->data = [
                        'user'  => true,
                        'phone' => $model->phone,
                        'type'  => "password",
                    ];

                    if ($user->password_hash  && (int) \Yii::$app->request->post('auth_submit_code_always') == 0) {
                        $rr->data = [
                            'user'  => true,
                            'phone' => $model->phone,
                            'type'  => "password",
                        ];
                    } else {
                        $this->_reserveCode(AuthCodeGuard::CHANNEL_SMS, $model->phone, $proofKey);
                        //Генерация, отправка и сохранение sms кода
                        $this->_generateAndSaveSmsCode($model->phone);

                        //Авторазиция по временному коду
                        $rr->data = [
                            'user'        => true,
                            'phone'       => $model->phone,
                            'type'        => "tmp-phone-code",
                            'left-repeat' => $this->getSessionAuthPhoneLeftRepeat(),
                        ];
                    }
                    

                } else {
                    //Место в лимитах занимаем до транзакции: откат регистрации не должен его освобождать
                    $this->_reserveCode(AuthCodeGuard::CHANNEL_SMS, $model->phone, $proofKey);

                    //Если пользователь не существует нужно создать
                    $t = \Yii::$app->db->beginTransaction();
                    try {

                        /*$class = \Yii::$app->user->identityClass;
                        $user = new $class();*/

                        $user = new CmsUser();

                        $user->phone = $model->phone;
                        if (!$user->save()) {
                            throw new Exception("Ошибка регистрации: ".print_r($user->errors, true));
                        }

                        //Генерация, отправка и сохранение sms кода
                        $this->_generateAndSaveSmsCode($model->phone);

                        $t->commit();

                        //Авторазиция по временному коду
                        $rr->data = [
                            'user'        => true,
                            'phone'       => $model->phone,
                            'type'        => "tmp-phone-code",
                            'left-repeat' => $this->getSessionAuthPhoneLeftRepeat(),
                        ];


                    } catch (\Exception $exception) {
                        $t->rollBack();
                        throw $exception;
                    }

                }
            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                $rr->success = false;
            }
        }

        return $rr;
    }


    /**
     * Авторизация пользователя через телефон
     *
     * @return array
     */
    public function actionAuthByCallcheckPhone()
    {
        $rr = new RequestResponse();

        //Запрос ajax post
        if ($rr->isRequestAjaxPost() && \Yii::$app->user->isGuest) {

            try {

                $model = new DynamicModel();
                $model->defineAttribute("phone", \Yii::$app->request->post('phone'));
                $model->addRule("phone", "required");
                $model->addRule("phone", PhoneValidator::class);

                if (!$model->validate()) {
                    throw new Exception("Некорректный номер телефона");
                }

                $proofKey = $this->getAuthCodeGuard()->requireProof(AuthCodeGuard::CHANNEL_CALL, \Yii::$app->request);
                $this->getAuthCodeGuard()->start(AuthCodeGuard::CHANNEL_CALL, $model->phone);

                $rr->success = true;
                $rr->message = '';

                /**
                 * @var $user CmsUser
                 */
                if ($user = CmsUser::find()->cmsSite()->phone($model->phone)->one()) {
                    //Если пользователь существует
                    //Нужно предложить ему авторизоваться с его паролем

                    if ($user->password_hash && (int) \Yii::$app->request->post('auth_submit_code_always') == 0) {
                        $rr->data = [
                            'user'  => true,
                            'phone' => $model->phone,
                            'type'  => "password",
                        ];
                    } else {
                        $this->_reserveCode(AuthCodeGuard::CHANNEL_CALL, $model->phone, $proofKey);
                        //Генерация, отправка и сохранение sms кода
                        $this->_generateAndSaveCallcheckCode($model->phone);

                        //Авторазиция по временному коду
                        $rr->data = [
                            'user'        => true,
                            'phone'       => $model->phone,
                            'type'        => "tmp-phone-code",
                            'left-repeat' => $this->getSessionCallcheckAuthPhoneLeftRepeat(),
                        ];
                    }



                } else {
                    //Место в лимитах занимаем до транзакции: откат регистрации не должен его освобождать
                    $this->_reserveCode(AuthCodeGuard::CHANNEL_CALL, $model->phone, $proofKey);

                    //Если пользователь не существует нужно создать
                    $t = \Yii::$app->db->beginTransaction();
                    try {

                        $class = \Yii::$app->user->identityClass;
                        $user = new $class();
                        $user->phone = $model->phone;
                        if (!$user->save()) {
                            throw new Exception("Ошибка регистрации: ".print_r($user->errors, true));
                        }

                        //Генерация, отправка и сохранение sms кода
                        $this->_generateAndSaveCallcheckCode($model->phone);

                        $t->commit();

                        //Авторазиция по временному коду
                        $rr->data = [
                            'user'        => true,
                            'phone'       => $model->phone,
                            'type'        => "tmp-phone-code",
                            'left-repeat' => $this->getSessionCallcheckAuthPhoneLeftRepeat(),
                        ];


                    } catch (\Exception $exception) {
                        $t->rollBack();
                        throw $exception;
                    }

                }
            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                $rr->success = false;
            }
        }

        return $rr;
    }


    /**
     * Авторизация пользователя через телефон и пароль
     *
     * @return array
     */
    public function actionAuthByPhonePassword()
    {
        $rr = new RequestResponse();
        $rr->setResponseFormatJson();

        //Запрос ajax post
        if ($rr->isRequestAjaxPost() && \Yii::$app->user->isGuest) {

            try {

                $model = new DynamicModel();
                $model->defineAttribute("phone", \Yii::$app->request->post('phone'));
                $model->defineAttribute("password", \Yii::$app->request->post('password'));
                $model->addRule("phone", PhoneValidator::class);
                $model->addRule("phone", "required");
                $model->addRule("password", "required");

                if (!$model->validate()) {
                    throw new Exception("Некорректные данные для авторизации");
                }

                $rr->success = true;
                $rr->message = '';

                /**
                 * @var $user CmsUser
                 */
                if (!$user = CmsUser::find()->cmsSite()->phone($model->phone)->one()) {
                    throw new Exception("Некорректные данные для входа");
                }

                if (!$user->validatePassword($model->password)) {
                    throw new Exception("Некорректные данные для входа");
                }


                \Yii::$app->user->login($user, 3600 * 24 * 30);

                $rr->success = true;

                if ($ref = UrlHelper::getCurrent()->getRef()) {
                    $rr->redirect = $ref;
                } else {
                    $rr->redirect = \Yii::$app->user->getReturnUrl();;
                }

            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                $rr->success = false;
            }
        }

        return $rr;
    }

    public function actionAuthByCallcheckPhonePassword()
    {
        $rr = new RequestResponse();
        $rr->setResponseFormatJson();

        //Запрос ajax post
        if ($rr->isRequestAjaxPost() && \Yii::$app->user->isGuest) {

            try {

                $model = new DynamicModel();
                $model->defineAttribute("phone", \Yii::$app->request->post('phone'));
                $model->defineAttribute("password", \Yii::$app->request->post('password'));
                $model->addRule("phone", PhoneValidator::class);
                $model->addRule("phone", "required");
                $model->addRule("password", "required");

                if (!$model->validate()) {
                    throw new Exception("Некорректные данные для авторизации");
                }

                $rr->success = true;
                $rr->message = '';

                /**
                 * @var $user CmsUser
                 */
                if (!$user = CmsUser::find()->cmsSite()->phone($model->phone)->one()) {
                    throw new Exception("Некорректные данные для входа");
                }

                if (!$user->validatePassword($model->password)) {
                    throw new Exception("Некорректные данные для входа");
                }


                \Yii::$app->user->login($user, 3600 * 24 * 30);

                $rr->success = true;

                if ($ref = UrlHelper::getCurrent()->getRef()) {
                    $rr->redirect = $ref;
                } else {
                    $rr->redirect = \Yii::$app->user->getReturnUrl();;
                }

            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                $rr->success = false;
            }
        }

        return $rr;
    }


    /**
     * @return RequestResponse
     */
    public function actionAuthByPhoneSmsCode()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            if ($phone = $this->_checkCode(self::SESSION_AUTH_SMS_DATA, \Yii::$app->request->post('phone_code'))) {
                $userPhone = CmsUserPhone::find()->cmsSite()->andWhere(['value' => $phone])->one();

                if (!$userPhone) {
                    $rr->success = false;
                    $rr->message = 'Телефон не найден в базе';
                    return $rr;
                }

                if (!$userPhone->is_approved) {
                    $userPhone->is_approved = 1;
                    $userPhone->update(false, ['is_approved']);
                }


                \Yii::$app->user->login($userPhone->cmsUser, 3600 * 24 * 30);

                $rr->success = true;
                $rr->message = 'Авторизация прошла успешно';

                if ($ref = UrlHelper::getCurrent()->getRef()) {
                    $rr->redirect = $ref;
                } else {
                    $rr->redirect = \Yii::$app->getUser()->getReturnUrl();;
                }
            } else {
                $rr->success = false;
                $rr->message = 'Код некорректный или устарел. Проверьте его или запросите новый.';
            }
        }

        return $rr;
    }
    public function actionAuthByCallcheckPhoneCode()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            if ($phone = $this->_checkCode(self::SESSION_AUTH_CALLCHECK_DATA, \Yii::$app->request->post('phone_code'))) {
                $userPhone = CmsUserPhone::find()->cmsSite()->andWhere(['value' => $phone])->one();

                if (!$userPhone) {
                    $rr->success = false;
                    $rr->message = 'Телефон не найден в базе';
                    return $rr;
                }

                if (!$userPhone->is_approved) {
                    $userPhone->is_approved = 1;
                    $userPhone->update(false, ['is_approved']);
                }


                \Yii::$app->user->login($userPhone->cmsUser, 3600 * 24 * 30);

                $rr->success = true;
                $rr->message = 'Авторизация прошла успешно';

                if ($ref = UrlHelper::getCurrent()->getRef()) {
                    $rr->redirect = $ref;
                } else {
                    $rr->redirect = \Yii::$app->getUser()->getReturnUrl();;
                }
            } else {
                $rr->success = false;
                $rr->message = 'Код некорректный или устарел. Проверьте его или запросите новый.';
            }
        }

        return $rr;
    }


    /**
     * @return RequestResponse
     */
    public function actionAuthByEmailCode()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            if ($email = $this->_checkCode(self::SESSION_AUTH_EMAIL_DATA, \Yii::$app->request->post('email_code'))) {
                /**
                 * @var $userEmail CmsUserEmail
                 */
                $userEmail = CmsUserEmail::find()->cmsSite()->andWhere(['value' => $email])->one();

                if (!$userEmail) {
                    $rr->success = false;
                    $rr->message = 'Email не найден в базе';
                    return $rr;
                }

                if (!$userEmail->is_approved) {
                    $userEmail->is_approved = 1;
                    $userEmail->update(false, ['is_approved']);
                }

                \Yii::$app->user->login($userEmail->cmsUser, 3600 * 24 * 30);

                $rr->success = true;
                $rr->message = 'Авторизация прошла успешно';

                if ($ref = UrlHelper::getCurrent()->getRef()) {
                    $rr->redirect = $ref;
                } else {
                    $rr->redirect = \Yii::$app->getUser()->getReturnUrl();;
                }
            } else {
                $rr->success = false;
                $rr->message = 'Код некорректный или устарел. Проверьте его или запросите новый.';
            }
        }

        return $rr;
    }


    /**
     * @return RequestResponse
     */
    public function actionGeneratePhoneCode()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            try {

                if (!\Yii::$app->user->isGuest) {
                    throw new Exception("Некорректный запрос");
                }

                $phone = $this->_postedRecipient('phone');
                $proofKey = $this->getAuthCodeGuard()->requireProof(AuthCodeGuard::CHANNEL_SMS, \Yii::$app->request);
                $this->getAuthCodeGuard()->requireStarted(AuthCodeGuard::CHANNEL_SMS, $phone);
                $this->_reserveCode(AuthCodeGuard::CHANNEL_SMS, $phone, $proofKey);

                $this->_generateAndSaveSmsCode($phone);
                $rr->data = [
                    'left-repeat' => $this->getSessionAuthPhoneLeftRepeat(),
                ];

                $rr->message = "Проверочный код отправлен в SMS";
                $rr->success = true;

            } catch (\Exception $e) {
                $rr->success = false;
                $rr->message = $e->getMessage();
            }

        }

        return $rr;
    }
    /**
     * @return RequestResponse
     */
    public function actionGenerateCallcheckPhoneCode()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            try {

                if (!\Yii::$app->user->isGuest) {
                    throw new Exception("Некорректный запрос");
                }

                $phone = $this->_postedRecipient('phone');
                $proofKey = $this->getAuthCodeGuard()->requireProof(AuthCodeGuard::CHANNEL_CALL, \Yii::$app->request);
                $this->getAuthCodeGuard()->requireStarted(AuthCodeGuard::CHANNEL_CALL, $phone);
                $this->_reserveCode(AuthCodeGuard::CHANNEL_CALL, $phone, $proofKey);

                $this->_generateAndSaveCallcheckCode($phone);
                $rr->data = [
                    'left-repeat' => $this->getSessionCallcheckAuthPhoneLeftRepeat(),
                ];

                $rr->message = "Мы уже звоним вам!";
                $rr->success = true;

            } catch (\Exception $e) {
                $rr->success = false;
                $rr->message = $e->getMessage();
            }

        }

        return $rr;
    }

    /**
     * @return RequestResponse
     */
    public function actionGenerateEmailCode()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            try {

                if (!\Yii::$app->user->isGuest) {
                    throw new Exception("Некорректный запрос");
                }

                $email = $this->_postedRecipient('email');
                $proofKey = $this->getAuthCodeGuard()->requireProof(AuthCodeGuard::CHANNEL_EMAIL, \Yii::$app->request);
                $this->getAuthCodeGuard()->requireStarted(AuthCodeGuard::CHANNEL_EMAIL, $email);
                $this->_reserveCode(AuthCodeGuard::CHANNEL_EMAIL, $email, $proofKey);

                $this->_generateAndSaveEmailCode($email);
                $rr->data = [
                    'left-repeat' => $this->getSessionAuthEmailLeftRepeat(),
                ];

                $rr->message = "Проверочный код отправлен на email";
                $rr->success = true;

            } catch (\Exception $e) {
                $rr->success = false;
                $rr->message = $e->getMessage();
            }

        }

        return $rr;
    }


    /**
     * Авторизация пользователя через телефон
     *
     * @return array
     */
    public function actionAuthByEmail()
    {
        $rr = new RequestResponse();

        //Запрос ajax post
        if ($rr->isRequestAjaxPost() && \Yii::$app->user->isGuest) {

            try {

                $model = new DynamicModel();
                $model->defineAttribute("email", \Yii::$app->request->post('email'));
                $model->addRule("email", "required");
                $model->addRule("email", "email");

                if (!$model->validate()) {
                    throw new Exception("Некорректный email");
                }

                $proofKey = $this->getAuthCodeGuard()->requireProof(AuthCodeGuard::CHANNEL_EMAIL, \Yii::$app->request);
                $this->getAuthCodeGuard()->start(AuthCodeGuard::CHANNEL_EMAIL, $model->email);

                $rr->success = true;
                $rr->message = '';

                /**
                 * @var $user CmsUser
                 */
                if ($user = CmsUser::find()->cmsSite()->email($model->email)->one()) {
                    //Если пользователь существует
                    //Нужно предложить ему авторизоваться с его паролем

                    if ($user->password_hash  && (int) \Yii::$app->request->post('auth_submit_code_always') == 0) {
                        $rr->data = [
                            'user'  => true,
                            'email' => $model->email,
                            'type'  => "password",
                        ];
                    } else {
                        $this->_reserveCode(AuthCodeGuard::CHANNEL_EMAIL, $model->email, $proofKey);
                        //Генерация, отправка и сохранение sms кода
                        $this->_generateAndSaveEmailCode($model->email);
                        
                        //Авторазиция по временному коду
                        $rr->data = [
                            'user'        => true,
                            'email'       => $model->email,
                            'type'        => "tmp-email-code",
                            'left-repeat' => $this->getSessionAuthEmailLeftRepeat(),
                        ];
                    }
                    
                    


                } else {
                    //Место в лимитах занимаем до транзакции: откат регистрации не должен его освобождать
                    $this->_reserveCode(AuthCodeGuard::CHANNEL_EMAIL, $model->email, $proofKey);

                    //Если пользователь не существует нужно создать
                    $t = \Yii::$app->db->beginTransaction();
                    try {

                        /**
                         * @var $user CmsUser
                         */
                        /*$class = \Yii::$app->user->identityClass;
                        $user = new $class();*/
                        $user = new CmsUser();
                        $user->email = $model->email;
                        /*$user->email = "info@sitika.ru";
                        var_dump($user->validate());
                        die;*/
                        if (!$user->save()) {
                            throw new Exception("Ошибка регистрации: ".print_r($user->errors, true));
                        }

                        //Генерация, отправка и сохранение sms кода
                        $this->_generateAndSaveEmailCode($model->email);

                        $t->commit();

                        //Авторазиция по временному коду
                        $rr->data = [
                            'user'        => true,
                            'email'       => $model->email,
                            'type'        => "tmp-email-code",
                            'left-repeat' => $this->getSessionAuthEmailLeftRepeat(),
                        ];


                    } catch (\Exception $exception) {
                        $t->rollBack();
                        throw $exception;
                    }

                }
            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                $rr->success = false;
            }
        }

        return $rr;
    }

    /**
     * Авторизация пользователя через телефон и пароль
     *
     * @return array
     */
    public function actionAuthByEmailPassword()
    {
        $rr = new RequestResponse();

        //Запрос ajax post
        if ($rr->isRequestAjaxPost() && \Yii::$app->user->isGuest) {

            try {

                $model = new DynamicModel();
                $model->defineAttribute("email", \Yii::$app->request->post('email'));
                $model->defineAttribute("password", \Yii::$app->request->post('password'));
                $model->addRule("email", "email");
                $model->addRule("email", "required");
                $model->addRule("password", "required");

                if (!$model->validate()) {
                    throw new Exception("Некорректные данные для авторизации");
                }

                $rr->success = true;
                $rr->message = '';

                /**
                 * @var $user CmsUser
                 */
                if (!$user = CmsUser::find()->cmsSite()->email($model->email)->one()) {
                    throw new Exception("Некорректные данные для входа");
                }

                if (!$user->validatePassword($model->password)) {
                    throw new Exception("Некорректные данные для входа");
                }

                \Yii::$app->user->login($user, 3600 * 24 * 30);

                $rr->success = true;

                if ($ref = UrlHelper::getCurrent()->getRef()) {
                    $rr->redirect = $ref;
                } else {
                    $rr->redirect = \Yii::$app->user->getReturnUrl();;
                }

            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                $rr->success = false;
            }
        }

        return $rr;
    }

    /**
     * Генерация, сохранение в сессию и отправка sms кода
     *
     * @param $phone
     * @throws Exception
     */
    protected function _generateAndSaveCallcheckCode($phone)
    {
        //Если на этот номер уже отправили пароль
        if ($this->getSessionCallcheckAuthPhone() == $phone && $this->getSessionCallcheckAuthPhoneIsActual()) {

        } else {

            $sendId = $this->_takeReserved(AuthCodeGuard::CHANNEL_CALL, $phone);
            $message = \Yii::$app->cms->callcheckProvider->callcheck($phone);
            $code = $message->code;

            if ($message->isError) {
                $this->getAuthCodeGuard()->markError($sendId);
                throw new Exception("Звонок не удалось совершить: {$message->error_message}");
            }

            \Yii::$app->session->set(self::SESSION_AUTH_CALLCHECK_DATA, [
                'phone'      => $phone,
                'created_at' => time(),
                'phone_code' => $code,
                'send_id'    => $sendId,
                'attempts'   => 0,
            ]);
        }
    }

    /**
     * Генерация, сохранение в сессию и отправка sms кода
     *
     * @param $phone
     * @throws Exception
     */
    protected function _generateAndSaveSmsCode($phone)
    {
        //Если на этот номер уже отправили пароль
        if ($this->getSessionAuthPhone() == $phone && $this->getSessionAuthPhoneIsActual()) {

        } else {
            $code = random_int(1000, 9999);

            $text = "Ваш код подтверждения: {$code}. Наберите его в поле ввода.";
            $sendId = $this->_takeReserved(AuthCodeGuard::CHANNEL_SMS, $phone);
            $cmsSmsMessage = \Yii::$app->cms->smsProvider->send($phone, $text);

            if ($cmsSmsMessage->isError) {
                $this->getAuthCodeGuard()->markError($sendId);
                throw new Exception("Отправка sms не удалась: {$cmsSmsMessage->error_message}");
            }

            \Yii::$app->session->set(self::SESSION_AUTH_SMS_DATA, [
                'phone'      => $phone,
                'created_at' => time(),
                'phone_code' => $code,
                'send_id'    => $sendId,
                'attempts'   => 0,
            ]);
        }
    }

    protected function _generateAndSaveEmailCode($email)
    {
        //Если на этот номер уже отправили пароль
        if ($this->getSessionAuthEmail() == $email && $this->getSessionAuthEmailIsActual()) {

        } else {
            $code = random_int(1000, 9999);
            $sendId = $this->_takeReserved(AuthCodeGuard::CHANNEL_EMAIL, $email);

            \Yii::$app->mailer->view->theme->pathMap = ArrayHelper::merge(\Yii::$app->mailer->view->theme->pathMap, [
                '@app/mail' => [
                    '@skeeks/cms/mail-templates',
                ],
            ]);

            $result = \Yii::$app->mailer->compose('@app/mail/auth-by-email-code', [
                'code'     => $code,
            ])
                ->setFrom([\Yii::$app->cms->adminEmail => \Yii::$app->cms->appName.''])
                ->setTo($email)
                ->setSubject("Проверочный код для входа")
                ->send();


            if (!$result) {
                $this->getAuthCodeGuard()->markError($sendId);
                throw new Exception("Отправка email не удалась");
            }

            \Yii::$app->session->set(self::SESSION_AUTH_EMAIL_DATA, [
                'phone'      => $email,
                'created_at' => time(),
                'phone_code' => $code,
                'send_id'    => $sendId,
                'attempts'   => 0,
            ]);
        }
    }

    /** @var array канал => ['recipient' => ..., 'id' => ...] — занятое место в лимитах до отправки */
    private $_reservedCodes = [];

    /**
     * @return AuthCodeGuard
     */
    public function getAuthCodeGuard()
    {
        return \Yii::$app->authCodeGuard;
    }

    /**
     * Задание невидимой проверки браузера, см. AuthCodeGuard
     *
     * @return Response
     */
    public function actionChallenge()
    {
        \Yii::$app->response->headers->set('Cache-Control', 'no-store, private');
        return $this->asJson($this->getAuthCodeGuard()->proof()->issue());
    }

    /**
     * Занимает место в лимитах, если код действительно будет отправлен (прежний ещё не «остыл» — отправки нет).
     */
    protected function _reserveCode($channel, $recipient, $proofKey = null)
    {
        $isActual = [
            AuthCodeGuard::CHANNEL_SMS   => $this->getSessionAuthPhone() == $recipient && $this->getSessionAuthPhoneIsActual(),
            AuthCodeGuard::CHANNEL_CALL  => $this->getSessionCallcheckAuthPhone() == $recipient && $this->getSessionCallcheckAuthPhoneIsActual(),
            AuthCodeGuard::CHANNEL_EMAIL => $this->getSessionAuthEmail() == $recipient && $this->getSessionAuthEmailIsActual(),
        ];
        if (!$isActual[$channel]) {
            $this->_reservedCodes[$channel] = [
                'recipient' => $recipient,
                'id'        => $this->getAuthCodeGuard()->reserve($channel, $recipient, $proofKey),
            ];
        }
    }

    /**
     * Место, занятое _reserveCode(); отправка в обход него (контроллер проекта) занимает место сама.
     */
    protected function _takeReserved($channel, $recipient)
    {
        $reserved = $this->_reservedCodes[$channel] ?? null;
        unset($this->_reservedCodes[$channel]);
        if ($reserved && $reserved['recipient'] === $recipient) {
            return $reserved['id'];
        }

        return $this->getAuthCodeGuard()->reserve($channel, $recipient);
    }

    /**
     * Телефон или email повторной отправки в том же виде, что и на первом шаге
     */
    protected function _postedRecipient($attribute)
    {
        $model = new DynamicModel();
        $model->defineAttribute($attribute, \Yii::$app->request->post($attribute));
        $model->addRule($attribute, "required");
        $model->addRule($attribute, "string");
        $model->addRule($attribute, $attribute == 'phone' ? PhoneValidator::class : "email");
        if (!$model->validate()) {
            throw new Exception("Некорректный запрос");
        }

        return $model->{$attribute};
    }

    /**
     * Проверка введённого кода: срок действия и число попыток. Верный код срабатывает один раз.
     *
     * @return string|null телефон или email, которому отправлен код
     */
    protected function _checkCode($sessionKey, $input)
    {
        $data = (array)\Yii::$app->session->get($sessionKey);
        $code = (string)ArrayHelper::getValue($data, 'phone_code');
        $recipient = ArrayHelper::getValue($data, 'phone');
        $lifetime = (int)$this->getAuthCodeGuard()->settings()->codeMinutes * 60;

        if (!is_string($input) || trim($input) === '' || $code === '' || !$recipient
            || time() - (int)ArrayHelper::getValue($data, 'created_at') > $lifetime
        ) {
            return null;
        }

        $isAllowed = $this->getAuthCodeGuard()->useAttempt($data);
        $isCorrect = $isAllowed && hash_equals($code, trim($input));
        if ($isCorrect) {
            \Yii::$app->session->remove($sessionKey);
            return $recipient;
        }
        if (!$isAllowed) {
            // Исчерпанный код больше не подходит, время отправки остаётся для паузы перед следующим.
            $data['phone_code'] = '';
        }
        \Yii::$app->session->set($sessionKey, $data);

        return null;
    }

    const SESSION_AUTH_CALLCHECK_DATA = "auth_callcheck_data";
    const SESSION_AUTH_SMS_DATA = "auth_sms_data";
    const SESSION_AUTH_EMAIL_DATA = "auth_email_data";

    /**
     * @return array
     */
    public function getSessionCallcheckData()
    {
        return (array)\Yii::$app->session->get(self::SESSION_AUTH_CALLCHECK_DATA);
    }
    /**
     * @return array
     */
    public function getSessionSmsData()
    {
        return (array)\Yii::$app->session->get(self::SESSION_AUTH_SMS_DATA);
    }
    /**
     * @return array
     */
    public function getSessionEmailData()
    {
        return (array)\Yii::$app->session->get(self::SESSION_AUTH_EMAIL_DATA);
    }

    public function getSessionAuthPhone()
    {
        return (string)ArrayHelper::getValue($this->getSessionSmsData(), "phone");
    }

    public function getSessionAuthPhoneCode()
    {
        return (string)ArrayHelper::getValue($this->getSessionSmsData(), "phone_code");
    }

    public function getSessionAuthPhoneCreatedAt()
    {
        return (int)ArrayHelper::getValue($this->getSessionSmsData(), "created_at");
    }

    public function getSessionCallcheckAuthPhone()
    {
        return (string)ArrayHelper::getValue($this->getSessionCallcheckData(), "phone");
    }

    public function getSessionCallcheckAuthPhoneCode()
    {
        return (string)ArrayHelper::getValue($this->getSessionCallcheckData(), "phone_code");
    }

    public function getSessionCallcheckAuthPhoneCreatedAt()
    {
        return (int)ArrayHelper::getValue($this->getSessionCallcheckData(), "created_at");
    }

    public function getSessionCallcheckAuthPhoneDuration()
    {
        return (int)(time() - $this->getSessionCallcheckAuthPhoneCreatedAt());
    }

    public function getSessionAuthPhoneDuration()
    {
        return (int)(time() - $this->getSessionAuthPhoneCreatedAt());
    }

    public function getSessionAuthPhoneLeftRepeat()
    {
        return 60 * 3 - $this->getSessionAuthPhoneDuration();
    }

    public function getSessionCallcheckAuthPhoneLeftRepeat()
    {
        return 60 * 3 - $this->getSessionCallcheckAuthPhoneDuration();
    }

    /**
     * @return bool
     */
    public function getSessionAuthPhoneIsActual()
    {
        return (bool)($this->getSessionAuthPhoneLeftRepeat() > 0);
    }

    /**
     * @return bool
     */
    public function getSessionCallcheckAuthPhoneIsActual()
    {
        return (bool)($this->getSessionCallcheckAuthPhoneLeftRepeat() > 0);
    }


    public function getSessionAuthEmail()
    {
        return (string)ArrayHelper::getValue($this->getSessionEmailData(), "phone");
    }

    public function getSessionAuthEmailCode()
    {
        return (string)ArrayHelper::getValue($this->getSessionEmailData(), "phone_code");
    }

    public function getSessionAuthEmailCreatedAt()
    {
        return (int)ArrayHelper::getValue($this->getSessionEmailData(), "created_at");
    }

    public function getSessionAuthEmailDuration()
    {
        return (int)(time() - $this->getSessionAuthEmailCreatedAt());
    }

    public function getSessionAuthEmailLeftRepeat()
    {
        return 60 * 3 - $this->getSessionAuthEmailDuration();
    }

    /**
     * @return bool
     */
    public function getSessionAuthEmailIsActual()
    {
        return (bool)($this->getSessionAuthEmailLeftRepeat() > 0);
    }

}