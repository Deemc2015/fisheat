<?
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/main/include/prolog_before.php");

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Ldo\Deliverymap\RestaurantsTable;
use Ldo\Deliverymap\UserRestaurantsTable;

global $USER, $DB;

$APPLICATION->SetTitle("Администрирование");
$APPLICATION->AddChainItem("Партнёрский раздел", "/partners/");
$APPLICATION->AddChainItem("Администрирование");

$request = Context::getCurrent()->getRequest();

if ($request->getQuery('logout') === 'yes') {
    $USER->Logout();
    LocalRedirect('/partners/');
}

$siteId = 's1';
$moduleLoaded = Loader::includeModule('ldo.deliverymap');

// --- AJAX: сохранение привязки ресторанов к сотруднику ---
if ($request->isPost() && $request->getPost('ajax_user_restaurants')) {
    header('Content-Type: application/json; charset=utf-8');
    $response = ['success' => false, 'error' => 'Неизвестное действие'];

    try {
        if (!check_bitrix_sessid()) {
            throw new \Exception('Сессия истекла. Обновите страницу.');
        }
        if (!$moduleLoaded) {
            throw new \Exception('Модуль ldo.deliverymap не подключён.');
        }

        $action = $request->getPost('action');

        if ($action === 'save') {
            $userId = (int)$request->getPost('USER_ID');
            if ($userId <= 0) {
                throw new \Exception('Неверный сотрудник.');
            }

            $dbUser = UserTable::getList([
                'select' => ['ID'],
                'filter' => ['=ID' => $userId, '=LID' => $siteId],
                'limit' => 1,
            ])->fetch();
            if (!$dbUser) {
                throw new \Exception('Сотрудник не найден.');
            }

            $dbEmployee = $DB->Query("SELECT VALUE_ID FROM b_uts_user WHERE VALUE_ID = " . $userId . " AND UF_PEOPLE_UPR = 1");
            if (!$dbEmployee->Fetch()) {
                throw new \Exception('Пользователь не является сотрудником.');
            }

            $restaurantIds = array_map('intval', (array)$request->getPost('RESTAURANT_IDS'));
            $validIds = [];
            if (!empty($restaurantIds)) {
                $rsRest = RestaurantsTable::getList([
                    'select' => ['ID'],
                    'filter' => ['=ID' => $restaurantIds, '=SITE_ID' => $siteId],
                ]);
                while ($restaurant = $rsRest->fetch()) {
                    $validIds[] = (int)$restaurant['ID'];
                }
            }

            UserRestaurantsTable::replaceForUser($userId, $siteId, $validIds);
            $response = ['success' => true];
        }
    } catch (\Exception $e) {
        $response = ['success' => false, 'error' => $e->getMessage()];
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    die();
}

// --- Сотрудники текущего сайта s1 ---
$employees = [];
if ($moduleLoaded) {
    $employeeIds = [];
    $rsEmployeeIds = $DB->Query("SELECT VALUE_ID FROM b_uts_user WHERE UF_PEOPLE_UPR = 1");
    while ($employee = $rsEmployeeIds->Fetch()) {
        $employeeIds[] = (int)$employee['VALUE_ID'];
    }

    if (!empty($employeeIds)) {
        $rsUsers = UserTable::getList([
            'select' => ['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'EMAIL', 'ACTIVE'],
            'filter' => ['=ID' => $employeeIds, '=LID' => $siteId],
            'order' => ['LAST_NAME' => 'ASC', 'NAME' => 'ASC'],
        ]);
        while ($u = $rsUsers->fetch()) {
            $fio = trim((string)$u['LAST_NAME'] . ' ' . (string)$u['NAME'] . ' ' . (string)$u['SECOND_NAME']);
            $employees[] = [
                'ID' => (int)$u['ID'],
                'FIO' => $fio !== '' ? $fio : (string)$u['LOGIN'],
                'EMAIL' => (string)$u['EMAIL'],
                'ACTIVE' => $u['ACTIVE'] === 'Y',
                'RESTAURANT_IDS' => [],
            ];
        }
    }
}

// --- Рестораны текущего сайта s1 ---
$restaurants = [];
if ($moduleLoaded) {
    $rsRestaurants = RestaurantsTable::getList([
        'filter' => ['=SITE_ID' => $siteId],
        'order' => ['ID' => 'ASC'],
    ]);
    while ($restaurant = $rsRestaurants->fetch()) {
        $restaurants[] = [
            'ID' => (int)$restaurant['ID'],
            'NAME' => (string)$restaurant['NAME'],
        ];
    }
}

// --- Привязки ресторанов к сотрудникам ---
if ($moduleLoaded) {
    foreach ($employees as $index => $employee) {
        $employees[$index]['RESTAURANT_IDS'] = UserRestaurantsTable::getRestaurantIdsByUser($employee['ID'], $siteId);
    }
}

$partnersActivePage = 'admin';
$partnersPageTitle = 'Администрирование';
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/header.php");
?>

        <div class="p-main">
            <div class="p-section">
                <div class="p-section__header">
                    <h2 class="p-section__title">Управление ресторанами</h2>
                    <span style="font-size:13px; color:var(--color-muted);">Сайт: <?= htmlspecialchars($siteId) ?></span>
                </div>

                <div id="admin-message" style="display:none; padding:12px 16px; border-radius:8px; margin-bottom:16px;"></div>

                <?php if (!$moduleLoaded): ?>
                    <div style="background:rgba(231,76,60,.12); color:#e74c3c; padding:12px 16px; border-radius:8px; margin-bottom:16px;">
                        Модуль ldo.deliverymap не подключён.
                    </div>
                <?php elseif (empty($employees)): ?>
                    <div class="p-users-empty">Сотрудники не найдены</div>
                <?php elseif (empty($restaurants)): ?>
                    <div class="p-users-empty">Рестораны не найдены</div>
                <?php else: ?>
                    <div class="p-users-wrap">
                        <div style="overflow-x:auto;">
                            <table class="p-users-table">
                                <thead>
                                    <tr>
                                        <th>Сотрудник</th>
                                        <th>Email</th>
                                        <th>Рестораны</th>
                                        <th style="text-align:center;">Действия</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($employees as $employee): ?>
                                        <tr>
                                            <td>
                                                <div class="p-users-fio"><?= htmlspecialchars($employee['FIO']) ?></div>
                                                <?php if (!$employee['ACTIVE']): ?>
                                                    <div class="p-users-login">не активен</div>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($employee['EMAIL'] !== '' ? $employee['EMAIL'] : '—') ?></td>
                                            <td>
                                                <div id="user-restaurants-<?= (int)$employee['ID'] ?>">
                                                    <?php foreach ($restaurants as $restaurant): ?>
                                                        <label style="display:inline-flex; align-items:center; gap:6px; margin:0 16px 6px 0;">
                                                            <input type="checkbox" name="RESTAURANT_IDS[]" value="<?= (int)$restaurant['ID'] ?>" <?= in_array($restaurant['ID'], $employee['RESTAURANT_IDS'], true) ? 'checked' : '' ?>>
                                                            <span><?= htmlspecialchars($restaurant['NAME']) ?></span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </td>
                                            <td style="text-align:center;">
                                                <button type="button" class="p-btn p-btn--primary" onclick="saveUserRestaurants(<?= (int)$employee['ID'] ?>)">Сохранить</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

<script>
function showAdminMessage(text, isError) {
    var box = document.getElementById('admin-message');
    if (!box) {
        return;
    }
    box.textContent = text;
    box.style.display = 'block';
    box.style.background = isError ? 'rgba(231,76,60,.12)' : 'rgba(46,204,113,.12)';
    box.style.color = isError ? '#e74c3c' : '#2ecc71';
    clearTimeout(showAdminMessage._t);
    showAdminMessage._t = setTimeout(function () {
        box.style.display = 'none';
    }, 4000);
}

function saveUserRestaurants(userId) {
    var block = document.getElementById('user-restaurants-' + userId);
    if (!block) {
        return;
    }

    var fd = new FormData();
    fd.append('ajax_user_restaurants', '1');
    fd.append('action', 'save');
    fd.append('USER_ID', String(userId));
    fd.append('sessid', BX.bitrix_sessid());

    var inputs = block.querySelectorAll('input[name="RESTAURANT_IDS[]"]');
    for (var i = 0; i < inputs.length; i++) {
        if (inputs[i].checked) {
            fd.append('RESTAURANT_IDS[]', inputs[i].value);
        }
    }

    var xhr = new XMLHttpRequest();
    xhr.open('POST', window.location.pathname, true);
    xhr.onload = function () {
        var result = null;
        try {
            result = JSON.parse(xhr.responseText);
        } catch (e) {
            result = null;
        }

        if (result && result.success) {
            showAdminMessage('Сохранено', false);
        } else {
            showAdminMessage(result && result.error ? result.error : 'Не удалось сохранить.', true);
        }
    };
    xhr.onerror = function () {
        showAdminMessage('Ошибка сети. Изменение не сохранено.', true);
    };
    xhr.send(fd);
}
</script>

<?
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/footer.php");
