/**
 * Управление заказами (/orders/) — доска заказов по этапам готовки.
 *
 * Колонки доски — ЭТАПЫ ГОТОВКИ (Принят → Готовится → Готов → Передан),
 * они не зависят от статусов заказа. Этап хранит PHP-компонент ldo:orders.board
 * в служебном свойстве заказа orders_stage.
 *
 * Ресторан выбирается в выпадающем меню в шапке (по умолчанию «Все»).
 * Заказ переводится на другой этап перетаскиванием карточки (HTML5 drag & drop)
 * либо кнопкой «следующий этап». Данные — getList, смена этапа — setStage.
 */
(function () {
    "use strict";

    if (typeof BX === "undefined" || typeof BX.Vue3 === "undefined") {
        console.error("[ldo.orders] ui.vue3 не загружен");
        return;
    }

    const { reactive, computed, onMounted, onBeforeUnmount } = BX.Vue3;

    const REFRESH_MS = 30000;

    // Приведение данных к массиву
    const toArray = (value) => {
        if (Array.isArray(value)) return value;
        if (value && typeof value === "object") return Object.values(value);
        return [];
    };

    const KdsApp = {
        name: "OrdersApp",
        props: {
            data: { type: Object, default: () => ({}) },
        },
        setup(props) {
            // Данные приходят через rootProps (шаблон) или глобальную переменную
            const initial = (props && props.data && Object.keys(props.data).length ? props.data : null)
                || window.LDO_ORDERSBOARD_DATA || {};

            const state = reactive({
                restaurants: initial.RESTAURANTS || {},
                stages: toArray(initial.STAGES),
                statuses: toArray(initial.STATUSES),
                orders: toArray(initial.ORDERS),
                restaurant: initial.RESTAURANT || "",
                restaurantName: initial.RESTAURANT_NAME || "",
                daysBack: initial.DAYS_BACK || 1,
                serverTime: initial.SERVER_TIME || "",
                loading: false,
                error: "",
                autoRefresh: true,
                sound: true,
                deliverySettings: initial.DELIVERY_SETTINGS || {},
            });

            // Состояние перетаскивания карточки
            const drag = reactive({
                orderId: null,
                from: "",
                over: "",
            });

            // Текущее время для расчёта времени до доставки
            const clock = reactive({ ts: Date.now() });

            let timer = null;
            let clockTimer = null;

            // ID заказов, уже показанных на доске (для сигнала о новых заказах)
            let knownIds = state.orders.length
                ? new Set(state.orders.map((order) => Number(order.ID)))
                : null;

            // ============================================================
            // Звуковое оповещение о новом заказе
            // ============================================================

            let audioCtx = null;

            const unlockAudio = () => {
                if (audioCtx !== null) {
                    if (audioCtx.state === "suspended") {
                        audioCtx.resume().catch(() => {});
                    }
                    return;
                }
                try {
                    const Ctx = window.AudioContext || window.webkitAudioContext;
                    if (!Ctx) {
                        return;
                    }
                    audioCtx = new Ctx();
                } catch (e) {
                    audioCtx = null;
                }
            };

            const playBeep = () => {
                if (!state.sound) {
                    return;
                }
                unlockAudio();
                if (audioCtx === null) {
                    return;
                }
                try {
                    const now = audioCtx.currentTime;
                    const gain = audioCtx.createGain();
                    gain.gain.setValueAtTime(0.0001, now);
                    gain.gain.exponentialRampToValueAtTime(0.35, now + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.9);
                    gain.connect(audioCtx.destination);

                    [0, 0.28].forEach((offset) => {
                        const osc = audioCtx.createOscillator();
                        osc.type = "sine";
                        osc.frequency.setValueAtTime(880, now + offset);
                        osc.connect(gain);
                        osc.start(now + offset);
                        osc.stop(now + offset + 0.22);
                    });
                } catch (e) {
                    /* ignore */
                }
            };

            // В разделе всегда показывается доска (ресторан выбирается в шапке)
            const screen = computed(() => "board");

            // ============================================================
            // Загрузка данных
            // ============================================================

            const applyData = (data) => {
                if (!data) return;

                const orders = toArray(data.ORDERS);
                const nextIds = new Set(orders.map((order) => Number(order.ID)));

                // Новый заказ на доске — сигнал (первая загрузка не считается)
                if (knownIds !== null) {
                    let hasNew = false;
                    nextIds.forEach((id) => {
                        if (!knownIds.has(id)) {
                            hasNew = true;
                        }
                    });
                    if (hasNew) {
                        playBeep();
                    }
                }
                knownIds = nextIds;

                state.restaurants = data.RESTAURANTS || state.restaurants;
                state.stages = toArray(data.STAGES);
                state.statuses = toArray(data.STATUSES);
                state.orders = orders;
                state.restaurant = data.RESTAURANT || "";
                state.restaurantName = data.RESTAURANT_NAME || "";
                state.daysBack = data.DAYS_BACK || state.daysBack;
                state.serverTime = data.SERVER_TIME || "";
                state.deliverySettings = data.DELIVERY_SETTINGS || state.deliverySettings;
            };

            const load = () => {
                unlockAudio();
                state.loading = true;
                state.error = "";

                BX.ajax.runComponentAction("ldo:orders.board", "getList", {
                    mode: "class",
                    data: {
                        RESTAURANT: state.restaurant,
                        DAYS_BACK: state.daysBack,
                    },
                }).then((response) => {
                    state.loading = false;
                    const payload = response && response.data;
                    if (payload && payload.success && payload.data) {
                        applyData(payload.data);
                    } else {
                        state.error = (payload && payload.error) || "Не удалось загрузить заказы";
                    }
                }).catch(() => {
                    state.loading = false;
                    state.error = "Ошибка сети при загрузке заказов";
                });
            };

            const selectRestaurant = (xmlId, name) => {
                unlockAudio();
                knownIds = null;
                state.restaurant = xmlId;
                state.restaurantName = name || state.restaurants[xmlId] || "";
                load();
            };

            // Смена ресторана в выпадающем меню шапки
            const onRestaurantChange = () => {
                const xmlId = String(state.restaurant || "");
                if (xmlId === "all" || xmlId === "") {
                    selectRestaurant("all", "Все");
                } else {
                    selectRestaurant(xmlId, state.restaurants[xmlId] || "");
                }
            };

            const changeRestaurant = () => {
                selectRestaurant("all", "Все");
            };

            // ============================================================
            // Настройка стадий доски (состав, порядок, привязка к статусам)
            // ============================================================

            const settings = reactive({
                open: false,
                saving: false,
                error: "",
                draft: [],
                warningMinutes: 0,
                warningColor: "#f1c40f",
                dangerMinutes: 0,
                dangerColor: "#e74c3c",
            });

            const openSettings = () => {
                unlockAudio();
                settings.draft = state.stages.map((stage) => ({
                    ID: stage.ID,
                    NAME: stage.NAME,
                    STATUS_ID: stage.STATUS_ID || "",
                }));
                const delivery = state.deliverySettings || {};
                settings.warningMinutes = parseInt(delivery.WARNING_MINUTES, 10) || 0;
                settings.warningColor = delivery.WARNING_COLOR || "#f1c40f";
                settings.dangerMinutes = parseInt(delivery.DANGER_MINUTES, 10) || 0;
                settings.dangerColor = delivery.DANGER_COLOR || "#e74c3c";
                settings.error = "";
                settings.open = true;
            };

            const closeSettings = () => {
                settings.open = false;
                settings.error = "";
            };

            const addStage = () => {
                settings.draft.push({
                    ID: "",
                    NAME: "",
                    STATUS_ID: "",
                });
            };

            const removeStage = (index) => {
                settings.draft.splice(index, 1);
            };

            const moveStage = (index, delta) => {
                const target = index + delta;
                if (target < 0 || target >= settings.draft.length) {
                    return;
                }
                const item = settings.draft.splice(index, 1)[0];
                settings.draft.splice(target, 0, item);
            };

            const saveStages = () => {
                const payload = settings.draft
                    .filter((item) => String(item.NAME || "").trim() !== "")
                    .map((item) => ({
                        ID: item.ID || "",
                        NAME: String(item.NAME).trim(),
                        STATUS_ID: item.STATUS_ID || "",
                    }));

                if (!payload.length) {
                    settings.error = "Не задано ни одной стадии";
                    return;
                }

                settings.saving = true;
                settings.error = "";

                BX.ajax.runComponentAction("ldo:orders.board", "saveStages", {
                    mode: "class",
                    data: {
                        STAGES: payload,
                        DELIVERY_WARNING_MINUTES: settings.warningMinutes,
                        DELIVERY_WARNING_COLOR: settings.warningColor,
                        DELIVERY_DANGER_MINUTES: settings.dangerMinutes,
                        DELIVERY_DANGER_COLOR: settings.dangerColor,
                    },
                }).then((response) => {
                    settings.saving = false;
                    const result = response && response.data;
                    if (result && result.success) {
                        settings.open = false;
                        load();
                    } else {
                        settings.error = (result && result.error) || "Не удалось сохранить стадии";
                    }
                }).catch(() => {
                    settings.saving = false;
                    settings.error = "Ошибка сети при сохранении стадий";
                });
            };

            // ============================================================
            // Колонки-этапы и карточки
            // ============================================================

            const ordersByStage = (stageId) => state.orders.filter((order) => order.STAGE === stageId);

            const countIn = (stageId) => state.orders.filter((order) => order.STAGE === stageId).length;

            const stageName = (stageId) => {
                const column = state.stages.find((item) => item.ID === stageId);
                return column ? column.NAME : stageId;
            };

            // Печать заказа (единый шаблон /local/ajax/order_print.php)
            const printOrder = (order) => {
                if (!order || !order.ID) {
                    return;
                }
                window.open(
                    "/local/ajax/order_print.php?ID=" + encodeURIComponent(order.ID),
                    "_blank",
                    "width=380,height=640"
                );
            };

            // Секунды до желаемого времени доставки (null — время не задано)
            const deliverySeconds = (order) => {
                if (!order || !order.DELIVERY_AT) {
                    return null;
                }
                const target = new Date(order.DELIVERY_AT).getTime();
                if (isNaN(target)) {
                    return null;
                }
                return Math.ceil((target - clock.ts) / 1000);
            };

            // Таймер до доставки в формате ЧЧ:ММ:СС
            const deliveryText = (order) => {
                const seconds = deliverySeconds(order);
                if (seconds === null) {
                    return "";
                }
                const total = Math.max(0, seconds);
                const hours = Math.floor(total / 3600);
                const minutes = Math.floor((total % 3600) / 60);
                const secs = total % 60;
                const pad = (value) => (value < 10 ? "0" + value : String(value));
                return pad(hours) + ":" + pad(minutes) + ":" + pad(secs);
            };

            // Цвет по настроенным порогам (сначала критический, затем предупреждение)
            const deliveryColor = (order) => {
                const seconds = deliverySeconds(order);
                if (seconds === null) {
                    return "";
                }
                const minutes = Math.ceil(seconds / 60);
                const delivery = state.deliverySettings || {};
                const dangerMinutes = parseInt(delivery.DANGER_MINUTES, 10) || 0;
                const warningMinutes = parseInt(delivery.WARNING_MINUTES, 10) || 0;

                if (dangerMinutes > 0 && minutes <= dangerMinutes) {
                    return delivery.DANGER_COLOR || "";
                }
                if (warningMinutes > 0 && minutes <= warningMinutes) {
                    return delivery.WARNING_COLOR || "";
                }
                return "";
            };

            // Подсветка карточки цветом из настроек
            const deliveryCardStyle = (order) => {
                const color = deliveryColor(order);
                return color ? { boxShadow: "inset 0 0 0 2px " + color } : {};
            };

            // Цвет крупного времени
            const deliveryTextStyle = (order) => {
                const color = deliveryColor(order);
                return color ? { color: color } : {};
            };

            // Следующий этап по порядку колонок
            const nextStage = (stageId) => {
                const ids = state.stages.map((item) => item.ID);
                const index = ids.indexOf(stageId);
                if (index === -1 || index >= ids.length - 1) {
                    return "";
                }
                return ids[index + 1];
            };

            // ============================================================
            // Смена этапа готовки
            // ============================================================

            const setOrderStage = (orderId, stageId) => {
                if (!orderId || stageId === "") {
                    return;
                }

                state.loading = true;
                state.error = "";

                BX.ajax.runComponentAction("ldo:orders.board", "setStage", {
                    mode: "class",
                    data: {
                        ORDER_ID: orderId,
                        STAGE: stageId,
                    },
                }).then((response) => {
                    state.loading = false;
                    const payload = response && response.data;
                    if (payload && payload.success) {
                        // Оптимистично переносим карточку, затем синхронизируемся
                        state.orders = state.orders.map((item) => (
                            item.ID === orderId ? Object.assign({}, item, { STAGE: stageId }) : item
                        ));
                        load();
                    } else {
                        state.error = (payload && payload.error) || "Не удалось сменить этап";
                    }
                }).catch(() => {
                    state.loading = false;
                    state.error = "Ошибка сети при смене этапа";
                });
            };

            const moveOrder = (order, stageId) => {
                setOrderStage(order.ID, nextStage(stageId));
            };

            // ============================================================
            // Перетаскивание карточек между колонками
            // ============================================================

            const onDragStart = (order, event) => {
                drag.orderId = order.ID;
                drag.from = order.STAGE;
                drag.over = "";
                if (event && event.dataTransfer) {
                    event.dataTransfer.effectAllowed = "move";
                    // Некоторые браузеры требуют данные для начала перетаскивания
                    try {
                        event.dataTransfer.setData("text/plain", String(order.ID));
                    } catch (e) {
                        /* ignore */
                    }
                }
            };

            const onDragOver = (stageId, event) => {
                if (event) {
                    event.preventDefault();
                    if (event.dataTransfer) {
                        event.dataTransfer.dropEffect = "move";
                    }
                }
                drag.over = stageId;
            };

            const onDragLeave = (stageId) => {
                if (drag.over === stageId) {
                    drag.over = "";
                }
            };

            const onDrop = (stageId) => {
                const orderId = drag.orderId;
                const from = drag.from;

                drag.orderId = null;
                drag.from = "";
                drag.over = "";

                if (!orderId || stageId === "" || from === stageId) {
                    return;
                }

                setOrderStage(orderId, stageId);
            };

            const onDragEnd = () => {
                drag.orderId = null;
                drag.from = "";
                drag.over = "";
            };

            // ============================================================
            // Автообновление
            // ============================================================

            const startTimer = () => {
                stopTimer();
                timer = window.setInterval(() => {
                    if (state.autoRefresh && state.restaurant !== "" && !state.loading && drag.orderId === null) {
                        load();
                    }
                }, REFRESH_MS);
                // Тикающий таймер до доставки — раз в секунду
                clockTimer = window.setInterval(() => {
                    clock.ts = Date.now();
                }, 1000);
            };

            const stopTimer = () => {
                if (timer !== null) {
                    window.clearInterval(timer);
                    timer = null;
                }
                if (clockTimer !== null) {
                    window.clearInterval(clockTimer);
                    clockTimer = null;
                }
            };

            onMounted(() => {
                if (state.restaurant === "") {
                    state.restaurant = "all";
                    state.restaurantName = "Все";
                }
                if (state.orders.length === 0) {
                    load();
                }
                startTimer();
            });

            onBeforeUnmount(() => {
                stopTimer();
            });

            return {
                state,
                drag,
                settings,
                screen,
                load,
                selectRestaurant,
                onRestaurantChange,
                changeRestaurant,
                openSettings,
                closeSettings,
                addStage,
                removeStage,
                moveStage,
                saveStages,
                ordersByStage,
                countIn,
                stageName,
                printOrder,
                deliveryText,
                deliveryCardStyle,
                deliveryTextStyle,
                nextStage,
                moveOrder,
                onDragStart,
                onDragOver,
                onDragLeave,
                onDrop,
                onDragEnd,
            };
        },
        template: `
            <div class="kds-page">
                <header class="kds-head">
                    <h1 class="kds-head__title">Управление заказами</h1>
                    <div class="kds-head__tools">
                        <select
                            class="orders-select"
                            v-model="state.restaurant"
                            @change="onRestaurantChange"
                        >
                            <option value="all">Все</option>
                            <option v-for="(name, xmlId) in state.restaurants" :key="xmlId" :value="xmlId">{{ name }}</option>
                        </select>
                        <span class="kds-time">{{ state.serverTime }}</span>
                        <label class="kds-auto">
                            <input type="checkbox" v-model="state.autoRefresh">
                            Автообновление
                        </label>
                        <label class="kds-auto">
                            <input type="checkbox" v-model="state.sound">
                            Звук
                        </label>
                        <button type="button" class="kds-btn kds-btn--ghost" :disabled="state.loading" @click="load">
                            {{ state.loading ? 'Обновляю…' : 'Обновить' }}
                        </button>
                        <button
                            type="button"
                            class="kds-btn kds-btn--ghost"
                            title="Настройка стадий"
                            @click="openSettings"
                        >⚙</button>
                    </div>
                </header>

                <div v-if="state.error" class="kds-error">{{ state.error }}</div>

                <!-- Доска: колонки по этапам готовки -->
                <div class="kds-board">
                    <div class="kds-columns">
                        <div
                            v-for="column in state.stages"
                            :key="column.ID"
                            class="kds-column"
                            :class="{ 'kds-column--over': drag.over === column.ID }"
                            @dragover="onDragOver(column.ID, $event)"
                            @dragenter.prevent
                            @dragleave="onDragLeave(column.ID)"
                            @drop.prevent="onDrop(column.ID)"
                        >
                            <div class="kds-column__head">
                                <span class="kds-column__title">{{ column.NAME }}</span>
                                <span class="kds-column__count">{{ countIn(column.ID) }}</span>
                            </div>
                            <div class="kds-column__body">
                                <div v-if="!countIn(column.ID)" class="kds-column__empty">
                                    Перетащите заказ сюда
                                </div>

                                <div
                                    v-for="order in ordersByStage(column.ID)"
                                    :key="order.ID"
                                    class="kds-card"
                                    :class="{ 'kds-card--dragging': drag.orderId === order.ID }"
                                    :style="deliveryCardStyle(order)"
                                    draggable="true"
                                    @dragstart="onDragStart(order, $event)"
                                    @dragend="onDragEnd"
                                >
                                    <div class="kds-card__top">
                                        <span class="kds-card__num">№ {{ order.NUMBER }}</span>
                                        <span class="kds-card__time">{{ order.TIME_INSERT }}</span>
                                    </div>

                                    <div class="kds-card__meta">
                                        <span
                                            class="kds-badge"
                                            :class="order.IS_DELIVERY ? 'kds-badge--delivery' : (order.IS_PICKUP ? 'kds-badge--pickup' : 'kds-badge--none')"
                                        >
                                            {{ order.IS_DELIVERY ? 'Доставка' : (order.IS_PICKUP ? 'Самовывоз' : 'Без доставки') }}
                                        </span>
                                        <span v-if="order.PERSONS" class="kds-card__persons">{{ order.PERSONS }} персон</span>
                                    </div>

                                    <div v-if="order.IS_DELIVERY && order.ADDRESS" class="kds-card__addr">{{ order.ADDRESS }}</div>
                                    <div v-else-if="order.PICKUP_POINT" class="kds-card__addr">Точка: {{ order.PICKUP_POINT }}</div>
                                    <div v-if="state.restaurant === 'all' && order.RESTAURANT_NAME" class="kds-card__addr">{{ order.RESTAURANT_NAME }}</div>
                                    <div v-if="deliveryText(order)" class="kds-card__countdown">
                                        <span class="kds-card__countdown-label">До доставки</span>
                                        <span class="kds-card__countdown-value" :style="deliveryTextStyle(order)">{{ deliveryText(order) }}</span>
                                    </div>

                                    <ul v-if="order.ITEMS.length" class="kds-card__items">
                                        <li v-for="(item, index) in order.ITEMS" :key="index">
                                            <b>{{ item.QTY }}</b> × {{ item.NAME }}
                                        </li>
                                    </ul>
                                    <div v-else class="kds-card__items-empty">Нет состава заказа</div>

                                    <div v-if="order.COMMENT" class="kds-card__comment">{{ order.COMMENT }}</div>

                                    <div class="kds-card__footer">
                                        <span class="kds-card__sum">{{ order.PRICE }} ₽</span>
                                        <span class="kds-card__actions">
                                            <button
                                                v-if="nextStage(column.ID)"
                                                type="button"
                                                class="kds-btn kds-btn--primary kds-card__next"
                                                :disabled="state.loading"
                                                @click="moveOrder(order, column.ID)"
                                            >
                                                {{ stageName(nextStage(column.ID)) }}
                                            </button>
                                            <button
                                                type="button"
                                                class="kds-btn kds-btn--ghost kds-card__print"
                                                @click="printOrder(order)"
                                            >
                                                Печать
                                            </button>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Настройка стадий доски: состав, порядок, привязка к статусам -->
                <div v-if="settings.open" class="kds-modal">
                    <div class="kds-modal__box">
                        <div class="kds-modal__head">
                            <span class="kds-modal__title">Стадии доски</span>
                            <button type="button" class="kds-modal__close" @click="closeSettings">×</button>
                        </div>
                        <div class="kds-modal__body">
                            <div v-for="(stage, index) in settings.draft" :key="index" class="kds-modal__row">
                                <input
                                    type="text"
                                    class="kds-modal__name"
                                    v-model="stage.NAME"
                                    placeholder="Название стадии"
                                >
                                <select class="kds-modal__status" v-model="stage.STATUS_ID">
                                    <option value="">Не менять статус заказа</option>
                                    <option v-for="status in state.statuses" :key="status.ID" :value="status.ID">
                                        {{ status.NAME }}
                                    </option>
                                </select>
                                <span class="kds-modal__move">
                                    <button
                                        type="button"
                                        class="kds-modal__icon"
                                        :disabled="index === 0"
                                        @click="moveStage(index, -1)"
                                    >↑</button>
                                    <button
                                        type="button"
                                        class="kds-modal__icon"
                                        :disabled="index === settings.draft.length - 1"
                                        @click="moveStage(index, 1)"
                                    >↓</button>
                                    <button type="button" class="kds-modal__icon" @click="removeStage(index)">×</button>
                                </span>
                            </div>
                            <div v-if="!settings.draft.length" class="kds-empty">Нет стадий</div>

                            <div class="kds-modal__delivery">
                                <div class="kds-modal__delivery-title">Цвета времени до доставки</div>
                                <div class="kds-modal__delivery-row">
                                    <label>Предупреждение (мин)</label>
                                    <input type="number" min="0" class="kds-modal__minutes" v-model.number="settings.warningMinutes">
                                    <input type="color" class="kds-modal__color" v-model="settings.warningColor">
                                </div>
                                <div class="kds-modal__delivery-row">
                                    <label>Критично (мин)</label>
                                    <input type="number" min="0" class="kds-modal__minutes" v-model.number="settings.dangerMinutes">
                                    <input type="color" class="kds-modal__color" v-model="settings.dangerColor">
                                </div>
                            </div>

                            <div v-if="settings.error" class="kds-error">{{ settings.error }}</div>
                        </div>
                        <div class="kds-modal__foot">
                            <button type="button" class="kds-btn kds-btn--ghost" @click="addStage">Добавить стадию</button>
                            <span class="kds-modal__spacer"></span>
                            <button type="button" class="kds-btn kds-btn--ghost" @click="closeSettings">Отмена</button>
                            <button
                                type="button"
                                class="kds-btn kds-btn--primary"
                                :disabled="settings.saving"
                                @click="saveStages"
                            >{{ settings.saving ? 'Сохраняю…' : 'Сохранить' }}</button>
                        </div>
                    </div>
                </div>
            </div>
        `,
    };

    // Экспорт приложения — монтируется шаблоном компонента (templates/.default/template.php)
    window.BX.LDO = window.BX.LDO || {};
    window.BX.LDO.OrdersBoard = {
        OrdersApp: KdsApp,
    };
})();
