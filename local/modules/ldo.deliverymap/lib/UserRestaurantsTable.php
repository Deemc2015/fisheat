<?php
namespace Ldo\Deliverymap;

use Bitrix\Main\Entity;

/**
 * Привязка ресторанов к сотрудникам (пользователям сайта).
 *
 * Связь хранится в таблице ldo_delivery_user_restaurants:
 * USER_ID — пользователь, RESTAURANT_ID — ресторан, SITE_ID — сайт.
 */
class UserRestaurantsTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'ldo_delivery_user_restaurants';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', [
                'primary' => true,
                'autocomplete' => true,
            ]),
            new Entity\IntegerField('USER_ID', [
                'required' => true,
            ]),
            new Entity\IntegerField('RESTAURANT_ID', [
                'required' => true,
            ]),
            new Entity\StringField('SITE_ID', [
                'required' => true,
                'validation' => function () {
                    return [new Entity\Validator\Length(null, 2)];
                },
            ]),
        ];
    }

    /**
     * Список привязанных ресторанов для пользователя.
     *
     * @param int $userId
     * @param string $siteId
     * @return array
     */
    public static function getRestaurantIdsByUser($userId, $siteId)
    {
        $ids = [];

        $result = self::getList([
            'select' => ['RESTAURANT_ID'],
            'filter' => [
                '=USER_ID' => (int)$userId,
                '=SITE_ID' => (string)$siteId,
            ],
        ]);

        while ($row = $result->fetch()) {
            $ids[] = (int)$row['RESTAURANT_ID'];
        }

        return $ids;
    }

    /**
     * Полная замена привязок ресторанов для пользователя.
     *
     * @param int $userId
     * @param string $siteId
     * @param array $restaurantIds
     * @return void
     */
    public static function replaceForUser($userId, $siteId, array $restaurantIds)
    {
        $userId = (int)$userId;
        $siteId = (string)$siteId;

        $result = self::getList([
            'select' => ['ID'],
            'filter' => [
                '=USER_ID' => $userId,
                '=SITE_ID' => $siteId,
            ],
        ]);

        while ($row = $result->fetch()) {
            self::delete((int)$row['ID']);
        }

        $seen = [];
        foreach ($restaurantIds as $restaurantId) {
            $restaurantId = (int)$restaurantId;
            if ($restaurantId <= 0 || isset($seen[$restaurantId])) {
                continue;
            }
            $seen[$restaurantId] = true;

            self::add([
                'USER_ID' => $userId,
                'RESTAURANT_ID' => $restaurantId,
                'SITE_ID' => $siteId,
            ]);
        }
    }
}
