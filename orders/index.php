<?
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/main/include/prolog_before.php");

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\Extension;
use Ldo\Deliverymap\RestaurantsTable;
use Ldo\Deliverymap\UserRestaurantsTable;

global $USER;

$request = Context::getCurrent()->getRequest();
$siteId = 's1';

$deliveryLoaded = Loader::includeModule('ldo.deliverymap');

// Выход
if ($request->getQuery('logout') === 'yes') {
    $USER->Logout();
    LocalRedirect('/orders/');
}

// Вход
$authError = '';
if ($request->isPost() && $request->getPost('ORDERS_AUTH') === 'Y') {
    if (!check_bitrix_sessid()) {
        $authError = 'Сессия истекла. Обновите страницу.';
    } else {
        $login = trim((string)$request->getPost('LOGIN'));
        $password = (string)$request->getPost('PASSWORD');

        if ($login === '' || $password === '') {
            $authError = 'Введите логин и пароль.';
        } else {
            $result = $USER->Login($login, $password);
            if ($result === true || (is_object($result) && $result->isSuccess())) {
                LocalRedirect('/orders/');
            } else {
                $authError = 'Неверный логин или пароль.';
            }
        }
    }
}

$APPLICATION->SetTitle("Управление заказами");

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Управление заказами</title>
    <? $APPLICATION->ShowHead(); ?>
    <link rel="stylesheet" href="/kds/kds.css">
    <link rel="stylesheet" href="/orders/orders.css">
</head>
<?
if (!$USER->IsAuthorized()) {
    ?>
<body class="orders-body">
    <div class="orders-login">
        <h1 class="orders-login__title">Управление заказами</h1>
        <?php if ($authError !== ''): ?>
            <div class="orders-error"><?= htmlspecialchars($authError) ?></div>
        <?php endif; ?>
        <form method="post" action="/orders/">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="ORDERS_AUTH" value="Y">
            <label for="orders-login">Логин</label>
            <input type="text" id="orders-login" name="LOGIN" autocomplete="username">
            <label for="orders-password">Пароль</label>
            <input type="password" id="orders-password" name="PASSWORD" autocomplete="current-password">
            <button type="submit">Войти</button>
        </form>
    </div>
</body>
</html>
    <?
    return;
}

// Проверка привязки пользователя к ресторанам текущего сайта
$userId = (int)$USER->GetID();
$userRestaurantIds = $deliveryLoaded
    ? UserRestaurantsTable::getRestaurantIdsByUser($userId, $siteId)
    : [];

$userRestaurants = [];
if (!empty($userRestaurantIds)) {
    $rsRestaurants = RestaurantsTable::getList([
        'filter' => ['=ID' => $userRestaurantIds, '=SITE_ID' => $siteId],
        'order' => ['NAME' => 'ASC'],
    ]);
    while ($restaurant = $rsRestaurants->fetch()) {
        $userRestaurants[(int)$restaurant['ID']] = (string)$restaurant['NAME'];
    }
}

if (empty($userRestaurants)) {
    ?>
<body class="orders-body">
    <div class="orders-login">
        <h1 class="orders-login__title">Управление заказами</h1>
        <div class="orders-error">Нет доступа: пользователь не привязан ни к одному ресторану.</div>
        <a class="orders-btn orders-btn--ghost" href="/orders/?logout=yes">Выйти</a>
    </div>
</body>
</html>
    <?
    return;
}

Extension::load(['ui.vue3', 'ldo.ordersboard']);
?>
<body class="kds-body">
<?
$APPLICATION->IncludeComponent(
    'ldo:orders.board',
    '.default',
    [
        'COMPONENT_TEMPLATE' => '.default',
        // Этапы готовки кухни: Принят → Готовится → Готов → Передан
        'STAGES' => ['accepted', 'cooking', 'ready', 'handed'],
        'DAYS_BACK' => '1',
        'LIMIT' => '200',
    ],
    false
);
?>
</body>
</html>
