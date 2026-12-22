<?php
// Page markup [sx]w=...[/sx] runs only listed widgets with listed parameters. No database is needed.
define('YII_ENABLE_ERROR_HANDLER', false);
define('YII_DEBUG', false);
$vendor = (getenv('SKEEKS_APP_ROOT') ?: '/app').'/vendor';
require $vendor.'/autoload.php';
require $vendor.'/yiisoft/yii2/Yii.php';
new yii\console\Application(['id' => 'text-widget-markup-test', 'basePath' => __DIR__, 'vendorPath' => $vendor, 'extensions' => []]);

abstract class ProbeWidget
{
    public static $calls = [];
    public static function widget($config = [])
    {
        self::$calls[] = [static::class, $config];
        return '<form>FORM</form>';
    }
}
// Stands in for the real form widget, so that only the markup is tested here.
eval('namespace skeeks\modules\cms\form2\cmsWidgets\form2; class FormWidget extends \ProbeWidget {}');
class OtherWidget extends ProbeWidget {}

$skeeks = new skeeks\cms\Skeeks();
$skeeks->bootstrap(Yii::$app);
Yii::$app->set('skeeks', $skeeks);

$failed = false;
function check($ok, string $name): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ').$name."\n";
    $failed = $failed || !$ok;
}
// The real path: any rendered view goes through View::EVENT_AFTER_RENDER.
function page(string $html): string
{
    ProbeWidget::$calls = [];
    $file = tempnam(sys_get_temp_dir(), 'sx');
    file_put_contents($file, $html);
    try {
        return (new yii\web\View())->renderFile($file);
    } finally {
        unlink($file);
    }
}
function config(): array
{
    return ProbeWidget::$calls[0][1] ?? [];
}

$old = 'skeeks-modules-cms-form2-cmsWidgets-form2-FormWidget';
$form = '<form>FORM</form>';

foreach (['w=form&form_id=5', 'w=form&amp;form_id=5', "w=$old&form_id=5", 'w='.strtr($old, '-', '\\').'&form_id=5'] as $mark) {
    check(page("<p>[sx]{$mark}[/sx]</p>") === "<p>$form</p>" && (config()['form_id'] ?? null) === '5', 'form: '.$mark);
}
page('[sx]w=form&form_id=5[/sx]');
check(config() === ['form_id' => '5', 'namespace' => md5('w=form&form_id=5')], 'settings namespace is unchanged');
page('[sx]w=form&form_code=feedback&viewFile=with-messages&btnSubmit=Отправить заявку&namespace=page-form[/sx]');
check(config() == ['form_code' => 'feedback', 'viewFile' => 'with-messages', 'btnSubmit' => 'Отправить заявку', 'namespace' => 'page-form'], 'allowed parameters');
check(substr_count(page('[sx]w=form&form_id=5[/sx] и [sx]w=form&form_id=6[/sx]'), $form) === 2, 'two forms');

foreach (['w=OtherWidget', 'w=no-such-probe', 'w=yii-base-Widget', 'w[]=form', 'text', ''] as $mark) {
    $html = "<p>[sx]{$mark}[/sx]</p>";
    check(page($html) === $html && !ProbeWidget::$calls, 'left as text: '.$mark);
}

foreach (['successJs=alert(1)', 'afterValidateJs=x', 'btn_options[onclick]=x', 'activeFormConfig[id]=x', 'attributes[viewFile]=x',
    'on afterRun=phpinfo', 'as x=y', 'class=OtherWidget', '__class=OtherWidget', 'params[a]=b', 'cache_duration=1', 'viewFile=@app/views/x', 'viewFile=../x',
    'viewFile[]=x', 'btnSubmit=<b onclick=x>', 'btnSubmitClass="x', 'namespace[]=x', 'form_code=a%0Ab'] as $param) {
    page('[sx]w=form&form_id=5&'.$param.'[/sx]');
    check(count(ProbeWidget::$calls) === 1 && ProbeWidget::$calls[0][0] !== 'OtherWidget'
        && array_diff_key(config(), ['namespace' => 1]) === ['form_id' => '5'] && is_string(config()['namespace']), 'parameter dropped: '.$param);
}

$mark = '[sx]w=form&form_id=5[/sx]';
foreach (["<input value=\"$mark\">", "<input value='a > b $mark'>", "<title>$mark</title>", "<textarea>$mark</textarea>",
    "<script>var q = \"$mark\";</script>", "<script>var t = '</title>$mark';</script>", "<!-- $mark -->"] as $html) {
    check(page($html) === $html && !ProbeWidget::$calls, 'not page text: '.$html);
}
check(page("<input value=\"$mark\"><p title=\"it's\">$mark</p>") === "<input value=\"$mark\"><p title=\"it's\">$form</p>", 'text next to an attribute');
check(page("<b>[sx]</b><p>$mark</p>") === "<b>[sx]</b><p>$form</p>", 'stray opening mark does not swallow the page');
check(page('<script>'.str_repeat('a<b ', 400000)."</script><p>$mark</p>") !== '' && count(ProbeWidget::$calls) === 1, 'large page');

if (property_exists($skeeks, 'textWidgets')) {
    $skeeks->textWidgets['other'] = ['class' => OtherWidget::class, 'params' => ['count' => '~\A\d+\z~', 'on x' => '~~', 'class' => '~~']];
    check(page('[sx]w=other&count=3&on x=y&class=z[/sx]') === $form && config()['count'] === '3' && count(config()) === 2, 'project adds a widget');
} else {
    check(false, 'project adds a widget');
}
exit($failed ? 1 : 0);
