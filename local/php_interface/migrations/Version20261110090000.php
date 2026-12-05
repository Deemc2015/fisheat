<?php

namespace Sprint\Migration;

use Bitrix\Main\Application;

/**
 * Привязка ресторанов к сотрудникам партнёрского раздела:
 * таблица ldo_delivery_user_restaurants (пользователь — ресторан — сайт).
 */
class Version20261110090000 extends Version
{
    protected $description = "ldo.deliverymap: таблица привязки ресторанов к сотрудникам";

    protected $moduleVersion = "5.6.1";

    /**
     * @return bool|void
     */
    public function up()
    {
        $connection = Application::getConnection();
        $tableName = 'ldo_delivery_user_restaurants';

        if (!$connection->isTableExists($tableName)) {
            $connection->query(
                'CREATE TABLE `' . $tableName . '` ('
                . '`ID` int NOT NULL AUTO_INCREMENT, '
                . '`USER_ID` int NOT NULL, '
                . '`RESTAURANT_ID` int NOT NULL, '
                . '`SITE_ID` varchar(2) NOT NULL, '
                . 'PRIMARY KEY (`ID`), '
                . 'UNIQUE KEY `ux_user_restaurant` (`USER_ID`,`RESTAURANT_ID`), '
                . 'KEY `ix_site` (`SITE_ID`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8'
            );
        }

        return true;
    }

    /**
     * @return bool|void
     */
    public function down()
    {
        $connection = Application::getConnection();
        $tableName = 'ldo_delivery_user_restaurants';

        if ($connection->isTableExists($tableName)) {
            $connection->query('DROP TABLE `' . $tableName . '`');
        }

        return true;
    }
}
