<?php
/**
 * «Войти как…» (controllers\traits\ImpersonateActions): issue a one-time link
 * and show it once with «Скопировать».
 *
 * @var yii\web\View $this
 * @var skeeks\cms\models\CmsUser $model
 * @var string|null $url
 * @var string|null $error
 * @var int $minutes
 */

use yii\helpers\Html;
use yii\helpers\Url;

$name = Html::encode((string)$model->shortDisplayName);
?>
<div class="sx-impersonate">
<?php if ($error) : ?>
    <p class="sx-impersonate__error"><?= Html::encode($error); ?></p>
<?php elseif ($url) : ?>
    <p>Ссылка для входа под пользователем <strong><?= $name; ?></strong> готова. Она действует <?= $minutes; ?> мин. и срабатывает один раз. Повторно её показать нельзя.</p>
    <div class="sx-impersonate__link">
        <input type="text" class="form-control" readonly value="<?= Html::encode($url); ?>" id="sx-impersonate-url" aria-label="Ссылка для входа">
        <button type="button" class="btn btn-primary" id="sx-impersonate-copy">Скопировать</button>
    </div>
    <p class="sx-impersonate__hint">Откройте ссылку в окне инкогнито: так ваш собственный вход останется как есть. Вход под пользователем продлится не больше часа. Менять пароль, почту и телефон, удалять пользователя и выдавать доступы приложениям в нём нельзя. Все входы записываются в журнал.</p>
    <script>
        (function () {
            var input = document.getElementById('sx-impersonate-url');
            var button = document.getElementById('sx-impersonate-copy');
            button.addEventListener('click', function () {
                var done = function () { button.textContent = 'Скопировано'; };
                input.select();
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
                } else {
                    document.execCommand('copy');
                    done();
                }
            });
        })();
    </script>
<?php else : ?>
    <p>Вы увидите интерфейс так, как его видит <strong><?= $name; ?></strong>. Пароль пользователя не меняется.</p>
    <ul class="sx-impersonate__rules">
        <li>Ссылка действует <?= $minutes; ?> мин. и срабатывает один раз. Откройте её в окне инкогнито.</li>
        <li>Вход длится не больше часа. Внизу каждой страницы будет полоса «Вы вошли как…» с кнопкой «Выйти».</li>
        <li>Менять пароль, почту и телефон, удалять пользователя и выдавать доступы приложениям при таком входе нельзя.</li>
        <li>Выпуск ссылки, вход и выход записываются в журнал.</li>
    </ul>
    <?= Html::beginForm(Url::current(), 'post', ['data-pjax' => '0']); ?>
        <?= Html::submitButton('Выпустить ссылку', ['class' => 'btn btn-primary']); ?>
    <?= Html::endForm(); ?>
<?php endif; ?>
</div>
<?php
$this->registerCss(<<<CSS
.sx-impersonate { max-width: 560px; }
.sx-impersonate__link { display: flex; gap: 8px; margin: 12px 0; }
.sx-impersonate__link .form-control { flex: 1; min-width: 0; font-family: monospace; }
.sx-impersonate__hint, .sx-impersonate__rules { color: var(--sx-text-muted, #6b7280); }
.sx-impersonate__rules { padding-left: 18px; margin: 12px 0 16px; }
.sx-impersonate__error { color: var(--sx-danger, #b42318); }
CSS
);
