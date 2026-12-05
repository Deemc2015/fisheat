<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();

use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sale\Internals\BasketTable;
use Bitrix\Sale\Internals\OrderPropsGroupTable;
use Bitrix\Sale\Internals\OrderPropsTable;
use Bitrix\Sale\Internals\OrderPropsValueTable;
use Bitrix\Sale\Internals\OrderTable;
use Bitrix\Sale\Internals\PersonTypeTable;
use Bitrix\Sale\Internals\StatusTable;
use Bitrix\Sale\Registry;
use Bitrix\Sale\StatusLangTable;

/**
 * Компонент "Управление заказами" (доска заказов раздела /orders/).
 *
 * Логика:
 *   1) доступны только рестораны, привязанные текущему пользователю
 *      (ldo_delivery_user_restaurants, сайт SITE_ID);
 *   2) RESTAURANT='all' (по умолчанию) — заказы всех привязанных ресторанов;
 *      иначе — заказы выбранного ресторана, сгруппированные по ЭТАПАМ ГОТОВКИ
 *      (колонки доски: Принят → Готовится → Готов → Передан).
 *
 * Этапы готовки не зависят от статусов заказа: они хранятся в служебном
 * свойстве заказа orders_stage (UTIL=Y — покупателю не показывается), которое
 * компонент создаёт при первом обращении. Настройки стадий хранятся отдельно
 * от KDS — в опции модуля ldo.orders.
 *
 * Связь заказа с рестораном — свойство заказа RESTORAN_ID (XML_ID ресторана).
 *
 * Данные собирает PHP, рисует Vue-приложение (расширение ldo.orders на ui.vue3).
 */
class OrdersBoard extends \CBitrixComponent implements Controllerable
{
	/** @var string Код служебного свойства заказа с этапом готовки */
	const STAGE_PROP_CODE = 'orders_stage';

	/** @var string Модуль опций с конфигурацией стадий доски */
	const OPTION_MODULE = 'ldo.orders';

	/** @var string Имя опции с конфигурацией стадий доски */
	const OPTION_STAGES = 'stages';

	/** @var string Опции порогов и цветов времени до доставки */
	const OPTION_WARNING_MINUTES = 'delivery_warning_minutes';
	const OPTION_WARNING_COLOR   = 'delivery_warning_color';
	const OPTION_DANGER_MINUTES  = 'delivery_danger_minutes';
	const OPTION_DANGER_COLOR    = 'delivery_danger_color';

	/** @var string XML_ID выбранного ресторана */
	protected $restaurantXmlId = '';

	/**
	 * @var array Стадии-колонки доски:
	 * [['ID' => 'accepted', 'NAME' => 'Принят', 'STATUS_ID' => ''], ...]
	 *
	 * STATUS_ID — статус заказа сайта, который выставляется при переводе
	 * заказа на эту стадию. Пусто — реальный статус не меняется.
	 */
	protected $stages = [];

	/** @var array Статусы заказов сайта: [['ID' => 'N', 'NAME' => 'Новый'], ...] */
	protected $statuses = [];

	/** @var int За сколько дней показывать заказы */
	protected $daysBack = 1;

	/** @var int Максимум заказов на доске */
	protected $limit = 200;

	/** @var int ID служебного свойства заказа (0 — не найдено/не создано) */
	protected static $stagePropId = null;

	/**
	 * Этапы готовки по умолчанию: код => название.
	 *
	 * @return array
	 */
	protected function getDefaultStageNames(): array
	{
		return [
			'accepted' => 'Принят',
			'cooking'  => 'Готовится',
			'ready'    => 'Готов',
			'handed'   => 'Передан',
		];
	}

	/**
	 * Значения по умолчанию для параметров компонента.
	 *
	 * @return array
	 */
	protected function getDefaults(): array
	{
		return [
			'STAGES'    => array_keys($this->getDefaultStageNames()),
			'DAYS_BACK' => 1,
			'LIMIT'     => 200,
		];
	}

	public function onPrepareComponentParams($arParams)
	{
		$defaults = $this->getDefaults();

		if (!isset($arParams['STAGES']) || !is_array($arParams['STAGES']) || empty($arParams['STAGES'])) {
			$arParams['STAGES'] = $defaults['STAGES'];
		}
		if (!isset($arParams['STAGE_NAMES']) || !is_array($arParams['STAGE_NAMES'])) {
			$arParams['STAGE_NAMES'] = [];
		}

		$arParams['DAYS_BACK'] = max(1, (int)($arParams['DAYS_BACK'] ?? $defaults['DAYS_BACK']));
		$arParams['LIMIT']     = max(1, (int)($arParams['LIMIT'] ?? $defaults['LIMIT']));

		return $arParams;
	}

	public function executeComponent()
	{
		if (!Loader::includeModule('sale')) {
			$this->arResult['ERROR'] = 'Модуль sale не подключен.';
			$this->includeComponentTemplate();
			return;
		}

		$this->initStages();

		// Ресторан можно задать параметром компонента или GET-параметром ?RESTAURANT=<xml_id>.
		// Пустое значение или 'all' — заказы всех привязанных ресторанов.
		$request = Context::getCurrent()->getRequest();
		$xmlId = trim((string)$request->getQuery('RESTAURANT'));
		if ($xmlId === '') {
			$xmlId = trim((string)($this->arParams['RESTAURANT'] ?? ''));
		}
		$this->restaurantXmlId = ($xmlId === '' || $xmlId === 'all') ? 'all' : $xmlId;

		$this->arResult = $this->collectData();

		$this->includeComponentTemplate();
	}

	/**
	 * Конфигурация AJAX-действий.
	 *
	 * @return array
	 */
	public function configureActions()
	{
		return [
			'getList'    => ['prefilters' => []],
			'setStage'   => ['prefilters' => []],
			'saveStages' => ['prefilters' => []],
		];
	}

	/**
	 * AJAX: данные доски (используется для автообновления).
	 *
	 * @return array
	 */
	public function getListAction()
	{
		global $USER;

		if (!Loader::includeModule('sale')) {
			return ['success' => false, 'error' => 'Модуль sale не найден'];
		}
		if (!$USER->IsAuthorized()) {
			return ['success' => false, 'error' => 'Требуется авторизация'];
		}

		$request = Context::getCurrent()->getRequest();

		$this->initStages();
		$this->daysBack = max(1, (int)($request->getPost('DAYS_BACK') ?: $this->arParams['DAYS_BACK']));
		$this->limit = (int)$this->arParams['LIMIT'];
		$xmlId = trim((string)$request->getPost('RESTAURANT'));
		$this->restaurantXmlId = ($xmlId === '' || $xmlId === 'all') ? 'all' : $xmlId;

		return [
			'success' => true,
			'data'    => $this->collectData(),
		];
	}

	/**
	 * AJAX: перевод заказа на другой этап готовки.
	 *
	 * @return array
	 */
	public function setStageAction()
	{
		global $USER;

		if (!Loader::includeModule('sale')) {
			return ['success' => false, 'error' => 'Модуль sale не найден'];
		}
		if (!$USER->IsAuthorized()) {
			return ['success' => false, 'error' => 'Требуется авторизация'];
		}

		$request = Context::getCurrent()->getRequest();
		$orderId = (int)$request->getPost('ORDER_ID');
		$stageId = trim((string)$request->getPost('STAGE'));

		if ($orderId <= 0 || $stageId === '') {
			return ['success' => false, 'error' => 'Не переданы ORDER_ID и STAGE'];
		}

		$this->initStages();

		$stage = null;
		foreach ($this->stages as $item) {
			if ($item['ID'] === $stageId) {
				$stage = $item;
				break;
			}
		}
		if ($stage === null) {
			return ['success' => false, 'error' => 'Неизвестная стадия: ' . $stageId];
		}

		// Стадия привязана к статусу сайта — меняем реальный статус заказа
		if (($stage['STATUS_ID'] ?? '') !== '') {
			$error = $this->setOrderStatus($orderId, (string)$stage['STATUS_ID']);
			if ($error !== '') {
				return ['success' => false, 'error' => $error];
			}
		}

		$error = $this->saveStage($orderId, $stageId);
		if ($error !== '') {
			return ['success' => false, 'error' => $error];
		}

		return ['success' => true, 'data' => ['ORDER_ID' => $orderId, 'STAGE' => $stageId]];
	}

	// ============================================================
	// Этапы готовки
	// ============================================================

	/**
	 * Инициализация стадий-колонок и списка статусов заказа сайта.
	 */
	protected function initStages()
	{
		$this->statuses = $this->getOrderStatuses();
		$this->stages = $this->getStagesConfig();
		$this->daysBack = (int)$this->arParams['DAYS_BACK'];
		$this->limit = (int)$this->arParams['LIMIT'];
	}

	/**
	 * Конфигурация стадий доски: сохранённая в опциях, иначе — из параметров
	 * компонента (STAGES/STAGE_NAMES), иначе — стадии по умолчанию.
	 *
	 * @return array [['ID' => ..., 'NAME' => ..., 'STATUS_ID' => ...], ...]
	 */
	/**
	 * Настройки времени до доставки: пороги (минуты) и цвета подсветки.
	 *
	 * @return array
	 */
	protected function getDeliverySettings(): array
	{
		$defaults = [
			'WARNING_MINUTES' => 0,
			'WARNING_COLOR'   => '',
			'DANGER_MINUTES'  => 0,
			'DANGER_COLOR'    => '',
		];

		try {
			return [
				'WARNING_MINUTES' => max(0, (int)Option::get(self::OPTION_MODULE, self::OPTION_WARNING_MINUTES, '0')),
				'WARNING_COLOR'   => $this->sanitizeColor((string)Option::get(self::OPTION_MODULE, self::OPTION_WARNING_COLOR, '')),
				'DANGER_MINUTES'  => max(0, (int)Option::get(self::OPTION_MODULE, self::OPTION_DANGER_MINUTES, '0')),
				'DANGER_COLOR'    => $this->sanitizeColor((string)Option::get(self::OPTION_MODULE, self::OPTION_DANGER_COLOR, '')),
			];
		} catch (\Throwable $e) {
			return $defaults;
		}
	}

	/**
	 * Допустимый цвет в формате #RRGGBB (иначе пустая строка).
	 *
	 * @param string $color
	 * @return string
	 */
	protected function sanitizeColor(string $color): string
	{
		$color = trim($color);

		return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '';
	}

	protected function getStagesConfig(): array
	{
		$raw = '';
		try {
			$raw = (string)Option::get(self::OPTION_MODULE, self::OPTION_STAGES, '');
		} catch (\Throwable $e) {
			$raw = '';
		}

		if ($raw !== '') {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				$stages = $this->normalizeStageList($decoded);
				if (!empty($stages)) {
					return $stages;
				}
			}
		}

		// Обратная совместимость: стадии из параметров компонента
		$fromParams = $this->normalizeStageList(
			$this->stagesFromParams((array)$this->arParams['STAGES'], (array)$this->arParams['STAGE_NAMES'])
		);

		return !empty($fromParams) ? $fromParams : $this->getDefaultStages();
	}

	/**
	 * Стадии по умолчанию (без привязки к статусам заказа).
	 *
	 * @return array
	 */
	protected function getDefaultStages(): array
	{
		return [
			['ID' => 'accepted', 'NAME' => 'Принят',    'STATUS_ID' => ''],
			['ID' => 'cooking',  'NAME' => 'Готовится', 'STATUS_ID' => ''],
			['ID' => 'ready',    'NAME' => 'Готов',     'STATUS_ID' => ''],
			['ID' => 'handed',   'NAME' => 'Передан',   'STATUS_ID' => ''],
		];
	}

	/**
	 * Стадии из параметров компонента (два вида: ['accepted', ...] и ['accepted' => 'Принят', ...]).
	 *
	 * @param array $stages
	 * @param array $names
	 * @return array
	 */
	protected function stagesFromParams(array $stages, array $names): array
	{
		$defaults = [];
		foreach ($this->getDefaultStages() as $stage) {
			$defaults[$stage['ID']] = $stage['NAME'];
		}

		$result = [];
		foreach ($stages as $key => $value) {
			// Поддерживаем два вида параметра: ['accepted', ...] и ['accepted' => 'Принят', ...]
			if (is_string($key) && $value !== '' && !is_numeric($key)) {
				$id = trim($key);
				$name = trim((string)$value);
			} else {
				$id = trim((string)$value);
				$name = '';
			}
			if ($id === '') {
				continue;
			}
			if ($name === '' && isset($names[$id])) {
				$name = trim((string)$names[$id]);
			}
			if ($name === '' && isset($defaults[$id])) {
				$name = $defaults[$id];
			}
			if ($name === '') {
				$name = $id;
			}

			$result[] = ['ID' => $id, 'NAME' => $name, 'STATUS_ID' => ''];
		}

		return $result;
	}

	/**
	 * Приведение произвольного списка стадий к формату [{ID, NAME, STATUS_ID}].
	 *
	 * @param array $stages
	 * @return array
	 */
	protected function normalizeStageList(array $stages): array
	{
		$result = [];
		$usedIds = [];

		foreach ($stages as $stage) {
			if (!is_array($stage)) {
				continue;
			}
			$id = trim((string)($stage['ID'] ?? ''));
			$name = trim((string)($stage['NAME'] ?? ''));
			$statusId = trim((string)($stage['STATUS_ID'] ?? ''));

			if ($name === '') {
				continue;
			}
			if ($id === '' || !preg_match('/^[A-Za-z0-9_]{1,32}$/', $id) || isset($usedIds[$id])) {
				$id = $this->generateStageId();
			}
			$usedIds[$id] = true;

			$result[] = [
				'ID'        => $id,
				'NAME'      => $name,
				'STATUS_ID' => $statusId,
			];
		}

		return $result;
	}

	/**
	 * Новый уникальный идентификатор стадии.
	 *
	 * @return string
	 */
	protected function generateStageId(): string
	{
		return 'stage_' . substr(md5(uniqid('', true)), 0, 8);
	}

	/**
	 * Статусы заказов сайта (b_sale_status, TYPE = O) с названиями для текущего языка.
	 *
	 * @return array [['ID' => 'N', 'NAME' => 'Новый'], ...]
	 */
	protected function getOrderStatuses(): array
	{
		$result = [];
		try {
			$rows = StatusTable::getList([
				'select' => ['ID', 'SORT', 'NAME' => 'STATUS_LANG.NAME'],
				'filter' => ['=TYPE' => StatusTable::TYPE_ORDER, '=STATUS_LANG.LID' => LANGUAGE_ID],
				'order'  => ['SORT' => 'ASC', 'ID' => 'ASC'],
			])->fetchAll();
		} catch (\Throwable $e) {
			$rows = [];
		}

		foreach ($rows as $row) {
			$id = (string)($row['ID'] ?? '');
			if ($id === '') {
				continue;
			}
			$name = trim((string)($row['NAME'] ?? ''));
			$result[] = [
				'ID'   => $id,
				'NAME' => $name !== '' ? $name : $id,
			];
		}

		return $result;
	}

	/**
	 * AJAX: сохранение конфигурации стадий доски
	 * (состав, порядок, привязка к статусам заказа сайта).
	 *
	 * @return array
	 */
	public function saveStagesAction()
	{
		global $USER;

		if (!Loader::includeModule('sale')) {
			return ['success' => false, 'error' => 'Модуль sale не найден'];
		}
		if (!$USER->IsAuthorized()) {
			return ['success' => false, 'error' => 'Требуется авторизация'];
		}

		$request = Context::getCurrent()->getRequest();
		$raw = $request->getPost('STAGES');
		if (!is_array($raw)) {
			return ['success' => false, 'error' => 'Не передан список стадий'];
		}

		$stages = $this->normalizeStageList($raw);
		if (empty($stages)) {
			return ['success' => false, 'error' => 'Не задано ни одной стадии'];
		}

		// Привязка возможна только к существующему статусу заказа сайта
		$statusIds = array_column($this->getOrderStatuses(), 'ID');
		foreach ($stages as &$stage) {
			if ($stage['STATUS_ID'] !== '' && !in_array($stage['STATUS_ID'], $statusIds, true)) {
				$stage['STATUS_ID'] = '';
			}
		}
		unset($stage);

		$delivery = [
			'WARNING_MINUTES' => max(0, (int)$request->getPost('DELIVERY_WARNING_MINUTES')),
			'WARNING_COLOR'   => $this->sanitizeColor((string)$request->getPost('DELIVERY_WARNING_COLOR')),
			'DANGER_MINUTES'  => max(0, (int)$request->getPost('DELIVERY_DANGER_MINUTES')),
			'DANGER_COLOR'    => $this->sanitizeColor((string)$request->getPost('DELIVERY_DANGER_COLOR')),
		];

		try {
			Option::set(self::OPTION_MODULE, self::OPTION_STAGES, json_encode($stages, JSON_UNESCAPED_UNICODE));
			Option::set(self::OPTION_MODULE, self::OPTION_WARNING_MINUTES, (string)$delivery['WARNING_MINUTES']);
			Option::set(self::OPTION_MODULE, self::OPTION_WARNING_COLOR, $delivery['WARNING_COLOR']);
			Option::set(self::OPTION_MODULE, self::OPTION_DANGER_MINUTES, (string)$delivery['DANGER_MINUTES']);
			Option::set(self::OPTION_MODULE, self::OPTION_DANGER_COLOR, $delivery['DANGER_COLOR']);
		} catch (\Throwable $e) {
			return ['success' => false, 'error' => $e->getMessage()];
		}

		return ['success' => true, 'data' => ['STAGES' => $stages, 'DELIVERY_SETTINGS' => $delivery]];
	}

	/**
	 * Первый этап доски (по умолчанию для заказов без сохранённого этапа).
	 *
	 * @return string
	 */
	protected function getFirstStageId(): string
	{
		return (string)($this->stages[0]['ID'] ?? '');
	}

	/**
	 * ID служебного свойства заказа orders_stage; при отсутствии — создаёт его
	 * для активных типов плательщиков. Возвращает 0, если свойство недоступно.
	 *
	 * @return int
	 */
	protected function getStagePropId(): int
	{
		if (static::$stagePropId !== null) {
			return static::$stagePropId;
		}

		static::$stagePropId = 0;

		try {
			// Свойство могло быть создано ранее — ищем по коду
			$exists = OrderPropsTable::getList([
				'select' => ['ID'],
				'filter' => ['=CODE' => self::STAGE_PROP_CODE],
				'limit'  => 1,
			])->fetch();
			if ($exists) {
				static::$stagePropId = (int)$exists['ID'];
				return static::$stagePropId;
			}

			// Создаём свойство для каждого активного типа плательщика
			$personTypeIds = [];
			try {
				$rows = PersonTypeTable::getList([
					'select' => ['ID'],
					'filter' => ['=ACTIVE' => 'Y'],
				])->fetchAll();
				foreach ($rows as $row) {
					$personTypeIds[(int)$row['ID']] = true;
				}
			} catch (\Throwable $e) {
				$personTypeIds = [];
			}

			// Запасной путь: типы плательщиков из уже существующих заказов сайта
			if (empty($personTypeIds)) {
				try {
					$rows = OrderTable::getList([
						'select' => ['PERSON_TYPE_ID'],
						'filter' => ['=LID' => SITE_ID],
						'group'  => ['PERSON_TYPE_ID'],
					])->fetchAll();
					foreach ($rows as $row) {
						$personTypeIds[(int)$row['PERSON_TYPE_ID']] = true;
					}
				} catch (\Throwable $e) {
					$personTypeIds = [];
				}
			}

			foreach (array_keys($personTypeIds) as $personTypeId) {
				// Группа свойств обязательна: берём существующую у типа плательщика
				// либо переиспользуем группу любого его свойства
				$groupId = 0;
				try {
					$group = OrderPropsGroupTable::getList([
						'select' => ['ID'],
						'filter' => ['=PERSON_TYPE_ID' => $personTypeId],
						'order'  => ['SORT' => 'ASC'],
						'limit'  => 1,
					])->fetch();
					if ($group) {
						$groupId = (int)$group['ID'];
					}
				} catch (\Throwable $e) {
					$groupId = 0;
				}
				if ($groupId <= 0) {
					try {
						$anyProp = OrderPropsTable::getList([
							'select' => ['PROPS_GROUP_ID'],
							'filter' => ['=PERSON_TYPE_ID' => $personTypeId, '>PROPS_GROUP_ID' => 0],
							'limit'  => 1,
						])->fetch();
						if ($anyProp) {
							$groupId = (int)$anyProp['PROPS_GROUP_ID'];
						}
					} catch (\Throwable $e) {
						$groupId = 0;
					}
				}
				if ($groupId <= 0) {
					continue;
				}

				$result = OrderPropsTable::add([
					'PERSON_TYPE_ID' => $personTypeId,
					'PROPS_GROUP_ID' => $groupId,
					'NAME'           => 'Этап готовки (управление заказами)',
					'CODE'           => self::STAGE_PROP_CODE,
					// Обязательное поле: свойство принадлежит заказу
					'ENTITY_TYPE'          => Registry::ENTITY_ORDER,
					'ENTITY_REGISTRY_TYPE' => Registry::REGISTRY_TYPE_ORDER,
					'TYPE'           => 'STRING',
					'REQUIRED'       => 'N',
					'UTIL'           => 'Y',
					'USER_PROPS'     => 'N',
					'IS_LOCATION'    => 'N',
					'IS_EMAIL'       => 'N',
					'IS_PROFILE_NAME' => 'N',
					'IS_PAY_NAME'    => 'N',
					'IS_FILTERED'    => 'N',
					'SORT'           => 500,
					'DEFAULT_VALUE'  => '',
					'MULTIPLE'       => 'N',
					'SETTINGS'       => ['SIZE' => 20, 'ROWS' => 1, 'MINLENGTH' => 0, 'MAXLENGTH' => 0],
				]);
				if ($result->isSuccess()) {
					$id = (int)$result->getId();
					if (static::$stagePropId === 0) {
						static::$stagePropId = $id;
					}
				}
			}
		} catch (\Throwable $e) {
			static::$stagePropId = 0;
		}

		return static::$stagePropId;
	}

	/**
	 * Этапы заказов одним запросом: ORDER_ID => код этапа.
	 *
	 * @param array $orderIds
	 * @return array
	 */
	protected function loadStages(array $orderIds): array
	{
		$stages = [];
		if (empty($orderIds)) {
			return $stages;
		}

		try {
			$rs = OrderPropsValueTable::getList([
				'select' => ['ORDER_ID', 'VALUE'],
				'filter' => ['=ORDER_ID' => $orderIds, '=CODE' => self::STAGE_PROP_CODE],
			]);
			while ($row = $rs->fetch()) {
				$stages[(int)$row['ORDER_ID']] = (string)$row['VALUE'];
			}
		} catch (\Throwable $e) {
			$stages = [];
		}

		return $stages;
	}

	/**
	 * Смена реального статуса заказа сайта (штатное сохранение заказа).
	 *
	 * @param int    $orderId
	 * @param string $statusId
	 * @return string Текст ошибки или пустая строка
	 */
	protected function setOrderStatus(int $orderId, string $statusId): string
	{
		if ($statusId === '') {
			return '';
		}

		try {
			$order = \Bitrix\Sale\Order::load($orderId);
			if (!$order) {
				return 'Заказ не найден';
			}
			if ((string)$order->getField('STATUS_ID') === $statusId) {
				return '';
			}
			$order->setField('STATUS_ID', $statusId);
			$result = $order->save();
			if (!$result->isSuccess()) {
				return implode('; ', $result->getErrorMessages());
			}
		} catch (\Throwable $e) {
			return $e->getMessage();
		}

		return '';
	}

	/**
	 * Сохранение этапа заказа (upsert служебного свойства).
	 *
	 * @param int    $orderId
	 * @param string $stageId
	 * @return string Текст ошибки или пустая строка
	 */
	protected function saveStage(int $orderId, string $stageId): string
	{
		$propId = $this->getStagePropId();
		if ($propId <= 0) {
			return 'Не удалось инициализировать свойство заказа «orders_stage»';
		}

		try {
			$exists = OrderPropsValueTable::getList([
				'select' => ['ID'],
				'filter' => ['=ORDER_ID' => $orderId, '=CODE' => self::STAGE_PROP_CODE],
				'limit'  => 1,
			])->fetch();

			if ($exists) {
				$result = OrderPropsValueTable::update((int)$exists['ID'], ['VALUE' => $stageId]);
			} else {
				$result = OrderPropsValueTable::add([
					'ORDER_ID'       => $orderId,
					'ORDER_PROPS_ID' => $propId,
					'NAME'           => 'Этап готовки (управление заказами)',
					'CODE'           => self::STAGE_PROP_CODE,
					'VALUE'          => $stageId,
					// Обязательные поля значения свойства: привязка к сущности «заказ»
					'ENTITY_ID'      => $orderId,
					'ENTITY_TYPE'    => Registry::ENTITY_ORDER,
				]);
			}

			if (!$result->isSuccess()) {
				return implode('; ', $result->getErrorMessages());
			}
		} catch (\Throwable $e) {
			return $e->getMessage();
		}

		return '';
	}

	// ============================================================
	// Сбор данных
	// ============================================================

	/**
	 * Полный набор данных для шаблона.
	 *
	 * @return array
	 */
	protected function collectData(): array
	{
		$restaurants = $this->getRestaurants();

		$columns = [];
		foreach ($this->stages as $stage) {
			$columns[] = [
				'ID'        => $stage['ID'],
				'NAME'      => $stage['NAME'],
				'STATUS_ID' => (string)($stage['STATUS_ID'] ?? ''),
				'COUNT'     => 0,
			];
		}

		$orders = [];
		$restaurantName = '';

		if ($this->restaurantXmlId === 'all') {
			$restaurantName = 'Все';
			$orders = $this->getOrdersByXmlIds(array_keys($restaurants), $restaurants);
		} elseif (isset($restaurants[$this->restaurantXmlId])) {
			$restaurantName = (string)$restaurants[$this->restaurantXmlId];
			$orders = $this->getOrdersByXmlIds([$this->restaurantXmlId], $restaurants);
		}

		foreach ($columns as $i => $column) {
			$cnt = 0;
			foreach ($orders as $order) {
				if ($order['STAGE'] === $column['ID']) {
					$cnt++;
				}
			}
			$columns[$i]['COUNT'] = $cnt;
		}

		return [
			'RESTAURANTS'       => $restaurants,
			'RESTAURANT'        => $this->restaurantXmlId,
			'RESTAURANT_NAME'   => $restaurantName,
			'STAGES'            => $columns,
			'STATUSES'          => $this->statuses,
			'ORDERS'            => $orders,
			'DAYS_BACK'         => $this->daysBack,
			'LIMIT'             => $this->limit,
			'DELIVERY_SETTINGS' => $this->getDeliverySettings(),
			'SERVER_TIME'       => date('H:i:s'),
			'SERVER_DATE'       => date('d.m.Y'),
		];
	}

	/**
	 * Список ресторанов: XML_ID => название (только активные с заполненным XML_ID).
	 *
	 * @return array
	 */
	protected function getRestaurants(): array
	{
		$restaurants = [];
		if (!Loader::includeModule('ldo.deliverymap')) {
			return $restaurants;
		}

		global $USER;
		$userId = (int)$USER->GetID();
		if ($userId <= 0) {
			return $restaurants;
		}

		$userRestaurantIds = [];
		try {
			$userRestaurantIds = \Ldo\Deliverymap\UserRestaurantsTable::getRestaurantIdsByUser($userId, SITE_ID);
		} catch (\Throwable $e) {
			$userRestaurantIds = [];
		}
		if (empty($userRestaurantIds)) {
			return $restaurants;
		}

		try {
			$list = \Ldo\Deliverymap\RestaurantsTable::getList([
				'filter' => ['=ID' => $userRestaurantIds, '=SITE_ID' => SITE_ID],
				'order'  => ['NAME' => 'ASC'],
			])->fetchAll();
			foreach ($list as $r) {
				$xmlId = (string)($r['XML_ID'] ?? '');
				// Заказы привязываются к ресторану по XML_ID — без него в доску не попадёт
				if ($xmlId !== '') {
					$restaurants[$xmlId] = (string)$r['NAME'];
				}
			}
		} catch (\Throwable $e) {
			$restaurants = [];
		}

		return $restaurants;
	}

	/**
	 * Заказы ресторанов с составом, данными доставки и этапом готовки.
	 *
	 * @param array $xmlIds
	 * @param array $restaurants Карта XML_ID => название
	 * @return array
	 */
	protected function getOrdersByXmlIds(array $xmlIds, array $restaurants): array
	{
		$orderIds = $this->getOrderIdsByRestaurants($xmlIds);
		if (empty($orderIds)) {
			return [];
		}

		$dateFrom = (new DateTime())->add('-' . $this->daysBack . ' days');

		$orders = [];
		$rsOrders = OrderTable::getList([
			'select' => [
				'ID', 'ACCOUNT_NUMBER', 'DATE_INSERT', 'PRICE', 'STATUS_ID', 'LID',
				'USER_DESCRIPTION', 'DELIVERY_ID', 'PAY_SYSTEM_ID', 'USER_ID',
				'USER.NAME', 'USER.LAST_NAME', 'USER.LOGIN',
			],
			'filter' => [
				'=ID' => $orderIds,
				'=LID' => SITE_ID,
				'>=DATE_INSERT' => $dateFrom,
			],
			'order' => ['DATE_INSERT' => 'ASC'],
			'limit' => $this->limit,
		]);
		while ($order = $rsOrders->fetch()) {
			$orders[] = $order;
		}

		if (empty($orders)) {
			return [];
		}

		$orderIds = array_column($orders, 'ID');
		$props = $this->loadOrderProps($orderIds);
		$baskets = $this->loadBaskets($orderIds);
		$deliveryClasses = $this->getDeliveryClassMap();
		$stages = $this->loadStages($orderIds);

		$allowedStages = array_column($this->stages, 'ID');
		$firstStage = $this->getFirstStageId();

		// Стадии, привязанные к статусам заказа сайта: STATUS_ID => ID стадии
		$stageByStatus = [];
		foreach ($this->stages as $stageItem) {
			$statusId = (string)($stageItem['STATUS_ID'] ?? '');
			if ($statusId !== '') {
				$stageByStatus[$statusId] = (string)$stageItem['ID'];
			}
		}

		$result = [];
		foreach ($orders as $order) {
			$orderProps = $props[$order['ID']] ?? [];
			$deliveryClass = (string)($deliveryClasses[(int)$order['DELIVERY_ID']] ?? '');

			$isDelivery = (strpos($deliveryClass, 'ZoneDelivery') !== false);
			$isPickup = (
				!$isDelivery
				&& $deliveryClass !== ''
				&& strpos($deliveryClass, 'EmptyDeliveryService') === false
			);

			$items = [];
			$itemsTotal = 0.0;
			foreach ($baskets[$order['ID']] ?? [] as $basket) {
				$qty = (float)$basket['QUANTITY'];
				$summary = (float)$basket['SUMMARY_PRICE'];
				$itemsTotal += $summary;
				$items[] = [
					'NAME'  => (string)$basket['NAME'],
					'QTY'   => $qty,
					'PRICE' => $this->fmtMoney($basket['PRICE']),
					'SUM'   => $this->fmtMoney($summary),
				];
			}

			// Этап: стадия, привязанная к текущему статусу заказа (например
			// «Передан в доставку»), иначе сохранённый этап, иначе первая стадия
			$statusStage = (string)($stageByStatus[(string)$order['STATUS_ID']] ?? '');
			$savedStage = (string)($stages[(int)$order['ID']] ?? '');
			if (!in_array($savedStage, $allowedStages, true)) {
				$savedStage = '';
			}
			$stage = $statusStage !== '' ? $statusStage : ($savedStage !== '' ? $savedStage : $firstStage);

			$fio = trim(
				(string)($orderProps['FIO'] ?? '')
				?: (' ' . (string)($order['USER_LAST_NAME'] ?? '') . ' ' . (string)($order['USER_NAME'] ?? '')
					?: (string)($order['USER_LOGIN'] ?? ''))
			);

			$orderXmlId = (string)($orderProps['RESTORAN_ID'] ?? '');
			$orderRestaurantName = (string)($restaurants[$orderXmlId] ?? $orderXmlId);

			$result[] = [
				'ID'            => (int)$order['ID'],
				'NUMBER'        => (string)($order['ACCOUNT_NUMBER'] !== '' ? $order['ACCOUNT_NUMBER'] : $order['ID']),
				'DATE_INSERT'   => $this->fmtDate($order['DATE_INSERT']),
				'TIME_INSERT'   => $this->fmtTime($order['DATE_INSERT']),
				'STAGE'         => $stage,
				'STATUS_ID'     => (string)$order['STATUS_ID'],
				'PRICE'         => $this->fmtMoney($order['PRICE']),
				'ITEMS_TOTAL'   => $this->fmtMoney($itemsTotal),
				'IS_DELIVERY'   => $isDelivery,
				'IS_PICKUP'     => $isPickup,
				'ADDRESS'       => $this->buildAddress($orderProps),
				'PICKUP_POINT'  => (string)($orderProps['NAME_RESTORAN'] ?? ''),
				'PERSONS'       => (string)($orderProps['COUNT_PERSON'] ?? ''),
				'DELIVERY_TIME' => $this->buildDeliveryTime($orderProps),
				'DELIVERY_AT'   => $this->buildDeliveryAt($orderProps),
				'COMMENT'       => (string)($order['USER_DESCRIPTION'] ?? ''),
				'FIO'           => $fio,
				'PHONE'         => (string)($orderProps['PHONE'] ?? ''),
				'ITEMS'           => $items,
				'RESTAURANT_NAME' => $orderRestaurantName,
			];
		}

		return $result;
	}

	/**
	 * ID заказов ресторанов (свойство заказа RESTORAN_ID = XML_ID ресторана).
	 *
	 * @param array $xmlIds
	 * @return int[]
	 */
	protected function getOrderIdsByRestaurants(array $xmlIds): array
	{
		$ids = [];
		if (empty($xmlIds)) {
			return [];
		}
		try {
			$rs = OrderPropsValueTable::getList([
				'select' => ['ORDER_ID'],
				'filter' => ['=CODE' => 'RESTORAN_ID', '=VALUE' => $xmlIds],
			]);
			while ($row = $rs->fetch()) {
				$ids[(int)$row['ORDER_ID']] = true;
			}
		} catch (\Throwable $e) {
			return [];
		}

		return array_keys($ids);
	}

	/**
	 * Свойства заказов одним запросом.
	 *
	 * @param array $orderIds
	 * @return array
	 */
	protected function loadOrderProps(array $orderIds): array
	{
		$props = [];
		if (empty($orderIds)) {
			return $props;
		}

		$rsProps = OrderPropsValueTable::getList([
			'select' => ['ORDER_ID', 'CODE', 'VALUE'],
			'filter' => ['=ORDER_ID' => $orderIds],
		]);
		while ($prop = $rsProps->fetch()) {
			$props[$prop['ORDER_ID']][$prop['CODE']] = (string)$prop['VALUE'];
		}

		return $props;
	}

	/**
	 * Состав заказов одним запросом.
	 *
	 * @param array $orderIds
	 * @return array
	 */
	protected function loadBaskets(array $orderIds): array
	{
		$baskets = [];
		if (empty($orderIds)) {
			return $baskets;
		}

		$rsBasket = BasketTable::getList([
			'select' => ['ID', 'ORDER_ID', 'NAME', 'PRICE', 'QUANTITY', 'SUMMARY_PRICE'],
			'filter' => ['=ORDER_ID' => $orderIds],
			'order'  => ['ID' => 'ASC'],
		]);
		while ($basket = $rsBasket->fetch()) {
			$baskets[$basket['ORDER_ID']][] = $basket;
		}

		return $baskets;
	}

	/**
	 * Карта ID службы доставки => имя класса обработчика
	 * (доставка = ZoneDelivery, самовывоз = остальные непустые).
	 *
	 * @return array
	 */
	protected function getDeliveryClassMap(): array
	{
		$map = [];
		try {
			$rs = \Bitrix\Sale\Delivery\Services\Table::getList([
				'select' => ['ID', 'CLASS_NAME'],
			]);
			while ($row = $rs->fetch()) {
				$map[(int)$row['ID']] = (string)$row['CLASS_NAME'];
			}
		} catch (\Throwable $e) {
			$map = [];
		}

		return $map;
	}

	/**
	 * Адрес доставки одной строкой.
	 *
	 * @param array $props
	 * @return string
	 */
	protected function buildAddress(array $props): string
	{
		$parts = [];
		if (!empty($props['ADDRESS'])) {
			$parts[] = (string)$props['ADDRESS'];
		} elseif (!empty($props['CITY'])) {
			$parts[] = (string)$props['CITY'];
		}
		if (!empty($props['PODEZD'])) {
			$parts[] = 'подъезд ' . $props['PODEZD'];
		}
		if (!empty($props['ETAG'])) {
			$parts[] = 'этаж ' . $props['ETAG'];
		}
		if (!empty($props['KVARTIRA'])) {
			$parts[] = 'кв. ' . $props['KVARTIRA'];
		}
		if (!empty($props['DOMOFON'])) {
			$parts[] = 'домофон: ' . $props['DOMOFON'];
		}

		return implode(', ', $parts);
	}

	/**
	 * Время доставки заказа.
	 *
	 * @param array $props
	 * @return string
	 */
	protected function buildDeliveryTime(array $props): string
	{
		if (($props['DEFAULT_TIME'] ?? '') === 'Y') {
			return 'Как можно скорее';
		}

		return (string)($props['DATE_TIME_DELIVERY'] ?? '');
	}

	/**
	 * Желаемое время доставки для расчёта обратного отсчёта (ISO-строка).
	 * Пустая строка — время не задано или выбрано «Как можно скорее».
	 *
	 * @param array $props
	 * @return string
	 */
	protected function buildDeliveryAt(array $props): string
	{
		$raw = trim((string)($props['DATE_TIME_DELIVERY'] ?? ''));
		if ($raw === '') {
			return '';
		}

		$date = \DateTime::createFromFormat('d.m.Y H:i', $raw);
		if ($date === false) {
			return '';
		}

		return $date->format('Y-m-d\TH:i:s');
	}

	/**
	 * Форматирование даты заказа.
	 *
	 * @param mixed $value
	 * @return string
	 */
	protected function fmtDate($value): string
	{
		if ($value instanceof \Bitrix\Main\Type\Date) {
			return $value->format('d.m.Y');
		}

		return (string)$value;
	}

	/**
	 * Форматирование времени заказа (ЧЧ:ММ).
	 *
	 * @param mixed $value
	 * @return string
	 */
	protected function fmtTime($value): string
	{
		if ($value instanceof \Bitrix\Main\Type\Date) {
			return $value->format('H:i');
		}

		return '';
	}

	/**
	 * Форматирование суммы.
	 *
	 * @param mixed $value
	 * @return string
	 */
	protected function fmtMoney($value): string
	{
		return number_format((float)$value, 2, '.', ' ');
	}
}
