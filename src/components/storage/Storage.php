<?php
/**
 * Storage
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010-2014 SkeekS (Sx)
 * @date 17.10.2014
 * @since 1.0.0
 */

namespace skeeks\cms\components\storage;

use skeeks\cms\helpers\StringHelper;
use skeeks\cms\models\StorageFile;
use Yii;
use yii\base\Exception;
use yii\base\Component;
use yii\helpers\ArrayHelper;
use yii\helpers\FileHelper;
use yii\httpclient\Client;
use yii\web\UploadedFile;
use yii\helpers\BaseUrl;

use \skeeks\sx\File;
use \skeeks\sx\Dir;


/*interface Storage
{
    public function add($file);
    public function update($storageFileSrc, $file);
    public function delete($storageFileSrc);


}*/

/**
 *
 * @property Cluster[] $clusters
 *
 * Class Storage
 * @package common\components\Storage
 */
class Storage extends Component
{
    public $components = [];

    /**
     *
     * Загрузить файл в хранилище, добавить в базу, вернуть модель StorageFile
     *
     * @param UploadedFile|string|File $file объект UploadedFile или File или rootPath до файла локально или http:// путь к файлу (TODO:: доделать)
     * @param array                    $data данные для сохранения в базу
     * @param null                     $clusterId идентификатор кластера по умолчанию будет выбран первый из конфигурации
     * @return StorageFile
     * @throws Exception
     */
    public function upload($file, $data = [], $clusterId = null)
    {
        //Для начала всегда загружаем файл во временную диррикторию
        $tmpdir = Dir::runtimeTmp();
        $tmpfile = $tmpdir->newFile();

        $original_file_name = '';

        if ($file instanceof UploadedFile) {
            $extension = UnsafeUploadExtension::check(File::object($file->name)->getExtension());
            $tmpfile->setExtension($extension);
            // Without a real extension the part after the dot belongs to the name.
            $original_file_name = $extension === '' ? $file->name : $file->getBaseName();

            if (!$file->saveAs($tmpfile->getPath())) {
                throw new Exception("Файл не загружен во временную диррикторию");
            }
        } else {

            if ($file instanceof File || (is_string($file) && BaseUrl::isRelative($file))) {
                /*print_r($file);die;*/
                $file = File::object($file);
                $original_file_name = $file->getBaseName();

                $tmpfile->setExtension(UnsafeUploadExtension::check($file->getExtension()));
                $tmpfile = $file->move($tmpfile);
            } else {
                if (is_string($file) && !BaseUrl::isRelative($file)) {

                    $client = new Client();
                    $response = $client
                        ->createRequest()
                        ->setUrl($file)
                        ->setOptions([
                            //'timeout' => 10,
                            'followLocation' => true,
                        ])
                        ->send();

                    if ($response->isOk) {
                        $file_content = $response->content;
                    } else {
                        throw new Exception("Не удалось скачать файл: {$file} " . $response->statusCode);
                    }

                    if (!$file_content) {
                        throw new Exception("Скачанный файл пустой: {$file}");
                    }
                    
                    $fileNameData = $file;

                    $pos = strpos($fileNameData, "?");
                    if ($pos !== false) {
                        $fileNameData = substr($fileNameData, 0, $pos);
                    }
                    
                    $extension = pathinfo($fileNameData, PATHINFO_EXTENSION);
                    
                    //Если расширение определено прям в названии файла
                    if ($extension) {
                        $fileNameData = str_replace(".{$extension}", "", $fileNameData);
                    }
                    
                    

                    $fileNameData = str_replace(".", "_", $fileNameData);
                    $fileNameData = str_replace("?", "_", $fileNameData);
                    $fileNameData = str_replace("&", "_", $fileNameData);

                    $original_file_name = pathinfo($fileNameData, PATHINFO_BASENAME);
                    
                    // Keep the download neutral until image detection resolves dynamic URLs.
                    $is_file_saved = file_put_contents($tmpfile, $file_content);

                    if (!$is_file_saved) {
                        throw new Exception("Не удалось сохранить файл");
                    }

                    try {
                        $mimeType = FileHelper::getMimeType($tmpfile->getPath(), null, false);
                        if (!$mimeType) {
                            throw new Exception("Не удалось определить расширение файла");
                        }

                        $extensions = FileHelper::getExtensionsByMimeType($mimeType);
                        foreach (['jpg', 'png', 'webp', 'gif'] as $imageExtension) {
                            if (in_array($imageExtension, $extensions, true)) {
                                $extension = $imageExtension;
                                break;
                            }
                        }
                        try {
                            $extension = UnsafeUploadExtension::check($extension);
                        } catch (UnsafeUploadExtension $e) {
                            // "get.php?id=1" names the script of the remote site, not the type of the file.
                            if (!$extensions) {
                                throw $e;
                            }
                            $extension = '';
                        }
                        if ($extension === '' && $extensions) {
                            $extension = UnsafeUploadExtension::check($extensions[0]);
                        }

                        if ($extension) {
                            $newFile = new File($tmpfile->getPath());
                            $newFile->setExtension($extension);
                            $tmpfile = $tmpfile->move($newFile);
                        }
                    } catch (\Throwable $e) {
                        $tmpfile->remove();
                        throw $e;
                    }

                    if ($extension && !strpos($original_file_name, ".")) {
                        $original_file_name = $original_file_name . "." . $extension;
                    }

                } else {
                    throw new Exception("Файл должен быть определен как \yii\web\UploadedFile или \skeeks\sx\File или string");
                }
            }
        }

        $newData = [];

        //$data["type"]       = $tmpfile->getType();
        $newData["mime_type"] = $tmpfile->getMimeType();
        $newData["size"] = $tmpfile->size()->getBytes();
        $newData["extension"] = $tmpfile->getExtension();
        $newData["original_name"] = $original_file_name;

                                    

        //Елси это изображение
        if ($tmpfile->getType() == 'image') {
            if (extension_loaded('gd')) {
                list($width, $height, $type, $attr) = getimagesize($tmpfile->toString());
                $newData["image_height"] = $height;
                $newData["image_width"] = $width;
            }

        }

        if ($cluster = $this->getCluster($clusterId)) {
            if ($newFileSrc = $cluster->upload($tmpfile)) {
                $newData = array_merge($newData, [
                    "cluster_id"   => $cluster->id,
                    "cluster_file" => $newFileSrc,
                ]);
            }
        }

        $data = array_merge((array) $newData, (array) $data);
        $file = new StorageFile($data);
        if (!$file->save()) {
            throw new Exception("Файл не сохранен: " . print_r($file->errors, true));
        }

        return $file;
    }

    protected $_clusters = null;

    /**
     * @return Cluster[]
     */
    public function getClusters()
    {
        if ($this->_clusters === null) {
            ArrayHelper::multisort($this->components, 'priority');

            foreach ($this->components as $id => $data) {
                if (!is_int($id)) {
                    $data['id'] = $id;
                }

                $cluster = \Yii::createObject($data);
                $this->_clusters[$cluster->id] = $cluster;
            }
        }

        return $this->_clusters;
    }


    /**
     * @param null $id
     * @return Cluster
     */
    public function getCluster($id = null)
    {
        if ($id == null) {
            foreach ($this->clusters as $clusterId => $cluster) {
                return $cluster;
            }
        } else {
            return ArrayHelper::getValue($this->clusters, $id);
        }
    }
}
