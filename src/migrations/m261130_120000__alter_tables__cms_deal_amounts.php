<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link https://skeeks.com/
 * @copyright 2010 SkeekS
 */

use yii\db\Migration;

/**
 * П4б. Суммы в связях услуги со счетами и платежами.
 *
 * cms_deal2bill.amount — доля счёта, приходящаяся на услугу;
 * cms_deal2payment.amount — сколько из платежа оплачено за услугу.
 * Пусто у старых записей — суммы неизвестны, история не пересчитывается.
 * Заполняет служба разноски платежей cms-shop.
 */
class m261130_120000__alter_tables__cms_deal_amounts extends Migration
{
    public function safeUp()
    {
        $this->addColumn('{{%cms_deal2bill}}', 'amount', $this->decimal(19, 4)->null()->comment('Доля счёта на услугу'));
        $this->addColumn('{{%cms_deal2payment}}', 'amount', $this->decimal(19, 4)->null()->comment('Оплачено за услугу из платежа'));
    }

    public function safeDown()
    {
        $this->dropColumn('{{%cms_deal2payment}}', 'amount');
        $this->dropColumn('{{%cms_deal2bill}}', 'amount');
    }
}
