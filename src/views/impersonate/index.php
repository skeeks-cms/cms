<?php
/**
 * The page of a link «Войти как пользователь» (controllers\ImpersonateController).
 * Standalone: no site theme, no counters, no external resources.
 *
 * @var yii\web\View $this
 * @var string|null $error
 * @var \skeeks\cms\models\CmsUser|null $current
 * @var bool $ready
 * @var bool $exited
 */

use yii\helpers\Html;

$exited = $exited ?? false;
$request = Yii::$app->request;
?><!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title><?= $exited ? 'Вы вышли' : 'Вход под пользователем' ?></title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box;
            font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f4f5f7; color: #1f2328; }
        .box { max-width: 440px; width: 100%; background: #fff; border-radius: 12px; padding: 28px; box-shadow: 0 4px 24px rgba(0,0,0,.08); }
        h1 { font-size: 20px; margin: 0 0 12px; }
        p { margin: 0 0 12px; color: #4b5563; }
        .error { color: #b42318; background: #fef3f2; border-radius: 8px; padding: 10px 12px; }
        .warn { color: #93370d; background: #fffaeb; border-radius: 8px; padding: 10px 12px; }
        button, .btn { display: inline-block; border: 0; border-radius: 8px; padding: 10px 18px; background: #b42318; color: #fff; font: 600 15px/1.3 inherit; cursor: pointer; text-decoration: none; }
        button[disabled] { opacity: .5; cursor: default; }
        @media (prefers-color-scheme: dark) {
            body { background: #111418; color: #e6e8eb; }
            .box { background: #1b1f24; box-shadow: none; }
            p { color: #aab1ba; }
            .error { background: #3a1512; color: #ffb4a8; }
            .warn { background: #33270b; color: #fcd68a; }
        }
    </style>
</head>
<body>
<div class="box">
<?php if ($exited): ?>
    <h1>Вы вышли</h1>
    <p>Вход под пользователем завершён. Это окно можно закрыть.</p>
<?php elseif (!$ready): ?>
    <h1>Вход под пользователем</h1>
    <p class="error">Вход под пользователем недоступен на этом сайте.</p>
<?php else: ?>
    <h1>Вход под пользователем</h1>
    <?php if ($error): ?>
        <p class="error"><?= Html::encode($error) ?></p>
        <p>Выпустите новую ссылку в карточке пользователя.</p>
    <?php else: ?>
        <p>Ссылку выпустил администратор. Она действует 5 минут и срабатывает один раз. Вход продлится не больше часа.</p>
        <?php if ($current): ?>
            <p class="warn">В этом браузере уже выполнен вход как <?= Html::encode($current->shortDisplayName) ?>. Вход по ссылке завершит его. Лучше откройте ссылку в окне инкогнито.</p>
        <?php endif; ?>
        <p class="error" id="sx-imp-missing" hidden>В ссылке нет ключа входа. Скопируйте ссылку целиком.</p>
        <form method="post" action="<?= Html::encode(\yii\helpers\Url::to(['/cms/impersonate/index'])) ?>" id="sx-imp-form">
            <?= Html::hiddenInput($request->csrfParam, $request->getCsrfToken()) ?>
            <input type="hidden" name="token" id="sx-imp-token" value="">
            <button type="submit" id="sx-imp-submit">Войти</button>
        </form>
        <script>
            (function () {
                var token = (location.hash || '').replace(/^#/, '');
                if (token) {
                    document.getElementById('sx-imp-token').value = token;
                    // The key leaves the address bar and the history at once.
                    history.replaceState(null, '', location.pathname + location.search);
                } else {
                    document.getElementById('sx-imp-missing').hidden = false;
                    document.getElementById('sx-imp-submit').disabled = true;
                }
            })();
        </script>
    <?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>
