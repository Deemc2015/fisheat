<?php
require($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php');

use Bitrix\Main\Context;

global $USER;

header('Content-Type: text/html; charset=utf-8');

if (!$USER->IsAuthorized()) {
    http_response_code(403);
    echo 'Требуется авторизация.';
    die();
}

$request = Context::getCurrent()->getRequest();
$orderId = (int)$request->getQuery('ID');

if ($orderId <= 0) {
    http_response_code(400);
    echo 'Неверный номер заказа.';
    die();
}

require($_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/include/order_print.php');

$orderData = ldoOrderPrintData($orderId);
if ($orderData === null) {
    http_response_code(404);
    echo 'Заказ не найден.';
    die();
}

echo ldoOrderPrintHtml($orderData);
die();
