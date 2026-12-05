<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Loader;
use Bitrix\Sale\Delivery\Services\Table as DeliveryServicesTable;
use Bitrix\Sale\Internals\BasketTable;
use Bitrix\Sale\Internals\OrderPropsValueTable;
use Bitrix\Sale\Internals\OrderTable;
use Bitrix\Sale\Internals\PaySystemActionTable;

/**
 * Единый шаблон печати заказа.
 *
 * Используется всеми разделами (партнёрский список заказов, /kds/, /orders/)
 * через страницу печати /local/ajax/order_print.php?ID=<ORDER_ID>.
 * Изменения в этом файле автоматически применяются во всех разделах.
 */

/**
 * Экранирование значения для HTML.
 *
 * @param mixed $value
 * @return string
 */
function ldoOrderPrintEsc($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Форматирование суммы.
 *
 * @param mixed $value
 * @return string
 */
function ldoOrderPrintMoney($value): string
{
    return number_format((float)$value, 2, '.', ' ');
}

/**
 * Разбор адреса на «Улица» и «Дом» (последняя часть после запятой).
 *
 * @param array $props
 * @return array{STREET: string, HOUSE: string}
 */
function ldoOrderPrintSplitAddress(array $props): array
{
    $address = trim((string)($props['ADDRESS'] ?? ''));
    $result = ['STREET' => $address, 'HOUSE' => ''];

    if (preg_match('/^(.*),\s*([^,]+)$/', $address, $matches) && trim($matches[1]) !== '') {
        $result['STREET'] = trim($matches[1]);
        $result['HOUSE'] = trim($matches[2]);
    }

    return $result;
}

/**
 * Данные заказа для печати.
 *
 * @param int $orderId
 * @return array|null
 */
function ldoOrderPrintData(int $orderId): ?array
{
    if ($orderId <= 0 || !Loader::includeModule('sale')) {
        return null;
    }

    $order = OrderTable::getList([
        'select' => [
            'ID', 'ACCOUNT_NUMBER', 'DATE_INSERT', 'PRICE', 'DISCOUNT_ALL',
            'STATUS_ID', 'LID', 'USER_ID', 'USER_DESCRIPTION', 'DELIVERY_ID', 'PAY_SYSTEM_ID',
            'USER.NAME', 'USER.LAST_NAME', 'USER.LOGIN', 'USER.EMAIL',
        ],
        'filter' => ['=ID' => $orderId],
        'limit' => 1,
    ])->fetch();

    if (!$order) {
        return null;
    }

    $props = [];
    $rsProps = OrderPropsValueTable::getList([
        'select' => ['CODE', 'VALUE'],
        'filter' => ['=ORDER_ID' => $orderId],
    ]);
    while ($prop = $rsProps->fetch()) {
        $props[(string)$prop['CODE']] = (string)$prop['VALUE'];
    }

    $items = [];
    $itemsTotal = 0.0;
    $promos = [];
    $rsBasket = BasketTable::getList([
        'select' => ['NAME', 'QUANTITY', 'PRICE', 'SUMMARY_PRICE', 'DISCOUNT_COUPON', 'DISCOUNT_NAME'],
        'filter' => ['=ORDER_ID' => $orderId],
        'order' => ['ID' => 'ASC'],
    ]);
    while ($basket = $rsBasket->fetch()) {
        $items[] = $basket;
        $itemsTotal += (float)$basket['SUMMARY_PRICE'];

        if (!empty($basket['DISCOUNT_COUPON'])) {
            $promos[] = 'Промокод: ' . $basket['DISCOUNT_COUPON'];
        } elseif (!empty($basket['DISCOUNT_NAME'])) {
            $promos[] = 'Акция: ' . $basket['DISCOUNT_NAME'];
        }
    }

    $deliveryClass = '';
    $deliveryName = '';
    if ((int)$order['DELIVERY_ID'] > 0) {
        $delivery = DeliveryServicesTable::getList([
            'select' => ['NAME', 'CLASS_NAME'],
            'filter' => ['=ID' => (int)$order['DELIVERY_ID']],
            'limit' => 1,
        ])->fetch();
        if ($delivery) {
            $deliveryName = (string)$delivery['NAME'];
            $deliveryClass = (string)$delivery['CLASS_NAME'];
        }
    }

    $paySystemName = '';
    if ((int)$order['PAY_SYSTEM_ID'] > 0) {
        $paySystem = PaySystemActionTable::getList([
            'select' => ['NAME'],
            'filter' => ['=ID' => (int)$order['PAY_SYSTEM_ID']],
            'limit' => 1,
        ])->fetch();
        if ($paySystem) {
            $paySystemName = (string)$paySystem['NAME'];
        }
    }

    $isDelivery = strpos($deliveryClass, 'ZoneDelivery') !== false;
    $isPickup = !$isDelivery
        && $deliveryClass !== ''
        && strpos($deliveryClass, 'EmptyDeliveryService') === false;

    $fio = trim((string)($props['FIO'] ?? ''));
    if ($fio === '') {
        $fio = trim((string)$order['USER_LAST_NAME'] . ' ' . (string)$order['USER_NAME']);
    }
    if ($fio === '') {
        $fio = (string)$order['USER_LOGIN'];
    }

    $address = ldoOrderPrintSplitAddress($props);

    $addressParts = [];
    if (!empty($props['ADDRESS'])) {
        $addressParts[] = (string)$props['ADDRESS'];
    } elseif (!empty($props['CITY'])) {
        $addressParts[] = (string)$props['CITY'];
    }
    if (!empty($props['PODEZD'])) {
        $addressParts[] = 'подъезд ' . $props['PODEZD'];
    }
    if (!empty($props['ETAG'])) {
        $addressParts[] = 'этаж ' . $props['ETAG'];
    }
    if (!empty($props['KVARTIRA'])) {
        $addressParts[] = 'кв. ' . $props['KVARTIRA'];
    }
    if (!empty($props['DOMOFON'])) {
        $addressParts[] = 'домофон: ' . $props['DOMOFON'];
    }
    $addressFull = implode(', ', $addressParts);

    $deliveryTime = trim((string)($props['DATE_TIME_DELIVERY'] ?? ''));
    if ($deliveryTime === '' && ($props['DEFAULT_TIME'] ?? '') === 'Y') {
        $deliveryTime = 'Как можно скорее';
    }

    $dateInsert = $order['DATE_INSERT'];
    $dateText = $dateInsert instanceof \Bitrix\Main\Type\Date
        ? $dateInsert->format('d.m.Y H:i')
        : (string)$dateInsert;

    return [
        'ID' => (int)$order['ID'],
        'NUMBER' => (string)($order['ACCOUNT_NUMBER'] !== '' ? $order['ACCOUNT_NUMBER'] : $order['ID']),
        'DATE_INSERT' => $dateText,
        'FIO' => $fio,
        'PHONE' => (string)($props['PHONE'] ?? ''),
        'DELIVERY_NAME' => $deliveryName,
        'PAY_SYSTEM_NAME' => $paySystemName,
        'USER_DESCRIPTION' => (string)($order['USER_DESCRIPTION'] ?? ''),
        'ADDRESS_FULL' => $addressFull,
        'DELIVERY_TIME' => $deliveryTime,
        'IS_DELIVERY' => $isDelivery,
        'IS_PICKUP' => $isPickup,
        'PICKUP_POINT' => (string)($props['NAME_RESTORAN'] ?? ''),
        'PERSONS' => (string)($props['COUNT_PERSON'] ?? ''),
        'ZONE_NAME' => (string)($props['zone_name'] ?? ''),
        'STREET' => $address['STREET'],
        'HOUSE' => $address['HOUSE'],
        'APARTMENT' => (string)($props['KVARTIRA'] ?? ''),
        'ENTRANCE' => (string)($props['PODEZD'] ?? ''),
        'FLOOR' => (string)($props['ETAG'] ?? ''),
        'ITEMS' => $items,
        'ITEMS_TOTAL' => $itemsTotal,
        'DISCOUNT_ALL' => (float)$order['DISCOUNT_ALL'],
        'PRICE' => (float)$order['PRICE'],
        'PROMOS' => array_values(array_unique($promos)),
    ];
}

/**
 * HTML-документ чека (единый шаблон печати).
 *
 * @param array $data
 * @return string
 */
function ldoOrderPrintHtml(array $data): string
{
    $row = static function (string $label, $value): string {
        $text = trim((string)($value ?? ''));
        if ($text === '' || $text === '—') {
            return '';
        }

        return '<div class="r"><span>' . ldoOrderPrintEsc($label) . '</span><b>' . ldoOrderPrintEsc($text) . '</b></div>';
    };

    $itemsHtml = '';
    if (!empty($data['ITEMS'])) {
        foreach ($data['ITEMS'] as $item) {
            $quantity = (float)$item['QUANTITY'];
            $itemsHtml .= '<div class="it"><div class="itn">' . ldoOrderPrintEsc($item['NAME']) . '</div>'
                . '<div class="itr"><span>' . $quantity . ' × ' . ldoOrderPrintMoney($item['PRICE']) . ' ₽</span>'
                . '<b>' . ldoOrderPrintMoney($item['SUMMARY_PRICE']) . ' ₽</b></div></div>';
        }
    } else {
        $itemsHtml = '<div class="mut">Нет данных о составе заказа</div>';
    }

    $specifics = '';
    if (!empty($data['IS_PICKUP'])) {
        $specifics = $row('Точка самовывоза', $data['PICKUP_POINT'])
            . $row('Количество персон', $data['PERSONS']);
    }
    if (!empty($data['IS_DELIVERY'])) {
        $specifics = $row('Количество персон', $data['PERSONS']);
    }

    $deliveryType = trim((string)$data['DELIVERY_NAME']);
    if ($deliveryType === '') {
        $deliveryType = !empty($data['IS_DELIVERY'])
            ? 'Доставка'
            : (!empty($data['IS_PICKUP']) ? 'Самовывоз' : '');
    }

    $top = '';
    if ($deliveryType !== '') {
        $top .= '<div class="big"><div class="big-label">Тип доставки</div>' . ldoOrderPrintEsc($deliveryType) . '</div>';
    }
    if (!empty($data['IS_DELIVERY'])) {
        if ($data['ADDRESS_FULL'] !== '') {
            $top .= '<div class="big"><div class="big-label">Адрес доставки</div>' . ldoOrderPrintEsc($data['ADDRESS_FULL']) . '</div>';
        }
        if ($data['ZONE_NAME'] !== '') {
            $top .= '<div class="big"><div class="big-label">Зона доставки</div>' . ldoOrderPrintEsc($data['ZONE_NAME']) . '</div>';
        }
        if ($data['DELIVERY_TIME'] !== '') {
            $top .= '<div class="big"><div class="big-label">Доставить к</div>' . ldoOrderPrintEsc($data['DELIVERY_TIME']) . '</div>';
        }
    } elseif (!empty($data['IS_PICKUP'])) {
        $top .= '<div class="big"><div class="big-label">Имя клиента</div>' . ldoOrderPrintEsc($data['FIO']) . '</div>';
        $top .= '<div class="big"><div class="big-label">Телефон</div>' . ldoOrderPrintEsc($data['PHONE']) . '</div>';
    }

    $css = '*{box-sizing:border-box;}'
        . 'body{font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#000;margin:0;padding:12px;width:320px;}'
        . 'h1{font-size:15px;text-align:center;margin:0 0 10px;}'
        . '.r{display:flex;justify-content:space-between;gap:10px;padding:2px 0;}'
        . '.r span{color:#444;}.r b{text-align:right;}'
        . '.sec{margin:8px 0 2px;font-weight:bold;border-top:1px dashed #999;padding-top:6px;}'
        . '.it{margin:4px 0;}.itn{font-weight:bold;}'
        . '.itr{display:flex;justify-content:space-between;gap:10px;}'
        . '.tot{margin-top:8px;border-top:1px dashed #999;padding-top:6px;}'
        . '.mut{color:#777;}.promo{margin-top:6px;font-style:italic;}'
        . '.big{margin:8px 0;font-size:16px;font-weight:bold;line-height:1.25;}'
        . '.big-label{font-size:10px;text-transform:uppercase;color:#666;font-weight:normal;margin-bottom:2px;}';

    $promoText = implode(', ', (array)$data['PROMOS']);

    return '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8">'
        . '<title>Заказ №' . ldoOrderPrintEsc($data['NUMBER']) . '</title>'
        . '<style>' . $css . '</style></head><body>'
        . '<h1>Заказ №' . ldoOrderPrintEsc($data['NUMBER']) . '</h1>'
        . $top
        . $row('Номер заказа', $data['NUMBER'])
        . $row('Заказ создан', $data['DATE_INSERT'])
        . $row('Имя', $data['FIO'])
        . $row('Контактный номер', $data['PHONE'])
        . $row('Способ оплаты', $data['PAY_SYSTEM_NAME'])
        . $row('Комментарий к заказу', $data['USER_DESCRIPTION'])
        . $specifics
        . '<div class="sec">Состав заказа</div>' . $itemsHtml
        . '<div class="tot">'
        . $row('Сумма товаров', ldoOrderPrintMoney($data['ITEMS_TOTAL']) . ' ₽')
        . $row('Скидка', ldoOrderPrintMoney($data['DISCOUNT_ALL']) . ' ₽')
        . $row('Сумма заказа', ldoOrderPrintMoney($data['PRICE']) . ' ₽')
        . '</div>'
        . ($promoText !== '' ? '<div class="promo">' . ldoOrderPrintEsc($promoText) . '</div>' : '')
        . '<script>window.addEventListener("load",function(){setTimeout(function(){window.print();},300);});</script>'
        . '</body></html>';
}
