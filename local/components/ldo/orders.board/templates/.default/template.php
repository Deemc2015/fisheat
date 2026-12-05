<? if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();
/** @var array $arParams */
/** @var array $arResult */

use Bitrix\Main\Web\Json;

/**
 * Шаблон "default": доска заказов раздела /orders/ рендерится Vue-приложением
 * (расширение ldo.ordersboard на ui.vue3). JS подключается ДО вывода компонента.
 *
 * Здесь — точка монтирования и передача данных (Model).
 */

try {
    $payload = Json::encode(
        $arResult,
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
} catch (\Throwable $e) {
    $payload = '{}';
}
?>
<div id="orders-board-vue" class="kds-board"></div>
<script>
    // Данные передаются двумя каналами: глобальная переменная + rootProps при createApp
    window.LDO_ORDERSBOARD_DATA = <?= $payload ?>;

    BX.ready(function () {
        if (typeof BX.Vue3 === "undefined") {
            console.error("[ldo.ordersboard] ui.vue3 не загружен");
            return;
        }
        if (typeof BX.LDO === "undefined" || typeof BX.LDO.OrdersBoard === "undefined") {
            console.error("[ldo.ordersboard] расширение ldo.ordersboard не загружено");
            return;
        }

        var BitrixVue = BX.Vue3.BitrixVue || BX.Vue3;
        var root = document.getElementById("orders-board-vue");
        if (!root) {
            return;
        }

        BitrixVue.createApp(BX.LDO.OrdersBoard.OrdersApp, {
            data: window.LDO_ORDERSBOARD_DATA,
        }).mount(root);
    });
</script>
