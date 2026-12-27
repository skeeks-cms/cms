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
        if ($this->module instanceof Application) {
            return parent::render($view, $params);
        }

        if (strpos($view, '/') && !strpos($view, '@app/views')) {
            return parent::render($view, $params);
        }

        $viewDir = "@app/views/modules/" . $this->module->id . '/' . $this->id;
        $viewApp = $viewDir . '/' . $view;

        if (isset(\Yii::$app->view->theme->pathMap['@app/views'])) {
            $tmpPaths = [];
            foreach (\Yii::$app->view->theme->pathMap['@app/views'] as $path) {
                $tmpPaths[] = $path . "/modules/" . $this->module->id . '/' . $this->id;
            }

            $tmpPaths[] = $this->viewPath;

            \Yii::$app->view->theme->pathMap = ArrayHelper::merge(\Yii::$app->view->theme->pathMap, [
                $viewDir => $tmpPaths
            ]);
        }

        return parent::render($viewApp, $params);
    }

    /**
     * Is there a file render() would take for this view. Looked for in the same folders: of the theme, of the project, of the module.
     * What is inside of the file is not a question here.
     */
    protected function hasView(string $view): bool
    {
        if ($this->module instanceof Application || (strpos($view, '/') && !strpos($view, '@app/views'))) {
            $path = strncmp($view, '@', 1) === 0 ? $view : $this->viewPath.'/'.$view;
            $map = [];
        } else {
            $dir = "@app/views/modules/".$this->module->id.'/'.$this->id;
            $path = $dir.'/'.$view;
            $map = [$dir => [$this->viewPath]];
        }
        $file = \Yii::getAlias($path);
        $theme = \Yii::$app->view->theme;
        if ($theme) {
            $folders = (array)($theme->pathMap['@app/views'] ?? []);
            $theme = clone $theme;
            foreach ($map as $dir => $own) {
                $map[$dir] = array_merge(array_map(static function ($folder) use ($dir) { return $folder.substr($dir, strlen('@app/views')); }, $folders), $own);
            }
            $theme->pathMap = $folders || !$map ? ArrayHelper::merge((array)$theme->pathMap, $map) : $theme->pathMap;
            $file = $theme->applyTo($file);
        }

        return is_file(pathinfo($file, PATHINFO_EXTENSION) === '' ? $file.'.php' : $file);
    }

    /**
     * @param string $view
     * @param array  $params
     * @return string
     */
    public function renderPartial($view, $params = [])
    {
        if ($this->module instanceof Application) {
            return parent::renderPartial($view, $params);
        }

        if (strpos($view, '/') && !strpos($view, '@app/views')) {
            return parent::renderPartial($view, $params);
        }

        $viewDir = "@app/views/modules/" . $this->module->id . '/' . $this->id;
        $viewApp = $viewDir . '/' . $view;

        if (isset(\Yii::$app->view->theme->pathMap['@app/views'])) {
            $tmpPaths = [];
            foreach (\Yii::$app->view->theme->pathMap['@app/views'] as $path) {
                $tmpPaths[] = $path . "/modules/" . $this->module->id . '/' . $this->id;
            }

            $tmpPaths[] = $this->viewPath;
            \Yii::$app->view->theme->pathMap = ArrayHelper::merge(\Yii::$app->view->theme->pathMap, [
                $viewDir => $tmpPaths
            ]);
        }

        return parent::renderPartial($viewApp, $params);
    }

}