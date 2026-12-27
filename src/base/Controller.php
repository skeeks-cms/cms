<?php
/**
 * Controller
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010-2014 SkeekS (Sx)
 * @date 03.11.2014
 * @since 1.0.0
 */

namespace skeeks\cms\base;

use yii\helpers\ArrayHelper;
use yii\web\Application;
use yii\web\Controller as YiiWebController;

/**
 * Class Controller
 * @package skeeks\cms\base
 */
class Controller extends YiiWebController
{
    /**
     * @param string $view
     * @param array $params
     * @return string
     */
    public function render($view, $params = [])
    {
        return parent::render($this->themedView($view), $params);
    }

    /**
     * @param string $view
     * @param array  $params
     * @return string
     */
    public function renderPartial($view, $params = [])
    {
        return parent::renderPartial($this->themedView($view), $params);
    }

    /**
     * The view as render() passes it to yii: a name alone is looked for in modules/<module>/<controller> of the theme's folders, then of the
     * project, then among the views of the module itself.
     */
    private function themedView($view)
    {
        if ($this->module instanceof Application || (strpos($view, '/') && !strpos($view, '@app/views'))) {
            return $view;
        }

        $viewDir = "@app/views/modules/".$this->module->id.'/'.$this->id;

        if (isset(\Yii::$app->view->theme->pathMap['@app/views'])) {
            $tmpPaths = [];
            foreach (\Yii::$app->view->theme->pathMap['@app/views'] as $path) {
                $tmpPaths[] = $path."/modules/".$this->module->id.'/'.$this->id;
            }
            $tmpPaths[] = $this->viewPath;

            \Yii::$app->view->theme->pathMap = ArrayHelper::merge(\Yii::$app->view->theme->pathMap, [
                $viewDir => $tmpPaths,
            ]);
        }

        return $viewDir.'/'.$view;
    }

    /**
     * Is there a file render() would take for this view. Yii itself is asked, by the very steps of View::render() and renderFile(); what is
     * inside of the file is not a question here.
     */
    protected function hasView(string $view): bool
    {
        $component = $this->getView();
        $find = new \ReflectionMethod($component, 'findViewFile');
        $find->setAccessible(true);
        try {
            $file = \Yii::getAlias($find->invoke($component, $this->themedView($view), $this));
        } catch (\yii\base\InvalidArgumentException $e) {
            return false;
        }

        return is_file($component->theme ? $component->theme->applyTo($file) : $file);
    }
}