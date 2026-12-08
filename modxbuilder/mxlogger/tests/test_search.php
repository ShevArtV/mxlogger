<?php
/**
 * Тест поиска грида (mxLoggerLogFilters): выборка как в getlist, подсчёт и
 * выборка как в экспорте, очистка настоящим процессором clear.
 *
 * Регрессы 1.3.4: `function` — зарезервированное слово MySQL 8 (ошибка 1064 на
 * любом поиске); \ % _ — служебные символы LIKE; апостроф с «;»/«union» xPDO
 * считал инъекцией и подменял условие на 2=1; «file:1» ломал очистку.
 *
 * Тестовые записи живут в одной дате (2000-01-01) — каждый случай фильтрует по
 * ней, поэтому очистка не трогает настоящие логи. В конце записи удаляются.
 *
 * Запуск на стенде (корень MODX — env MXLOGGER_BASE или argv[1], дефолт — cwd):
 *   ssh xorek 'docker exec -u www-data -w /home/host1860015/art-sites.ru/htdocs/mspaypalalt art-stands-php74 php modxbuilder/mxlogger/tests/test_search.php'
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$base = getenv('MXLOGGER_BASE') ?: (isset($argv[1]) ? $argv[1] : getcwd());
$base = rtrim($base, '/') . '/';
require_once $base . 'config.core.php';
require_once MODX_CORE_PATH . 'config/' . MODX_CONFIG_KEY . '.inc.php';
require_once MODX_CORE_PATH . 'model/modx/modx.class.php';

$modx = new modX();
$modx->initialize('mgr');
$modx->getService('error', 'error.modError');
$modx->setLogTarget('ECHO');
$modx->setLogLevel(modX::LOG_LEVEL_ERROR);

$corePath = $modx->getOption('mxlogger.core_path', null, $modx->getOption('core_path') . 'components/mxlogger/');
$modx->addPackage('mxlogger', $corePath . 'model/');
require_once MODX_CORE_PATH . 'model/modx/modprocessor.class.php';
require_once $corePath . 'processors/mgr/log/filters.php';
$clearClass = require $corePath . 'processors/mgr/log/clear.class.php';

$day = array('date_from' => '2000-01-01 00:00:00', 'date_to' => '2000-01-01 23:59:59');
$ts = strtotime('2000-01-01 12:00:00');
$rows = array(
    array('Задание оставлено в очереди: Нет активного заказа СДЭК для отмены', 'MsCdek2IntegrateServices\\Helpers\\Order', 'cancel', '/core/x.php', 12, 'sA', 'ipA', 1),
    array("O'Reilly; it's union", 'Foo', 'bar', 'a.php', 5, "s'q; x", 'ipB', 0),
    array('plain error', 'Bar', 'baz', 'b.php', 7, 's_b', 'ipC', 0),
    array("Done: it's; ok", 'Baz', 'qux', 'c.php', 120, 's%c', 'ipD', 0),
    array('100% done a_b', 'Q', 'w', 'd.php', 1, 's\d', 'ipE', 0),
    array('ошибка оплаты', 'Pay', 'run', 'e.php', 99, 'sF', 'ipF', 2),
    array('x', 'Zed', 'go', 'C:\\win\\f.php', 3, 'sG', 'ipG', 0),
    array('100 percent axb', 'R', 'r', 'g.php', 2, 'sH', 'ipH', 0),
);
// Ожидания — номера строк $rows (1-based).
$all = range(1, count($rows));
$cases = array(
    'error' => array(3), 'ошибка' => array(6), 'ОШИБКА' => array(6),
    'MsCdek2IntegrateServices\\Helpers' => array(1), '\\' => array(1, 7),
    '%' => array(5), '100%' => array(5), '_' => array(5), 'a_b' => array(5),
    'Foo::bar' => array(2), 'Foo::' => array(2), '::cancel' => array(1), ':can' => array(1), 'Order:' => array(1),
    '::' => $all, ':' => $all, 'php:' => $all,
    'x.php:12' => array(1), 'x.php:1' => array(1), 'c.php:12' => array(4), 'a.php:5' => array(2),
    'f.php:3' => array(7), 'C:\\win' => array(7), ':12' => array(1, 4), '12' => array(1, 4), '99' => array(6),
    "it's; ok" => array(4), "O'Reilly" => array(2), 'union' => array(2),
    'Задание оставлено в очереди: Нет активного заказа СДЭК для отмены' => array(1),
    'nomatch' => array(), '?' => array(), 'a;b' => array(),
);

// Фильтр «Польз/сессия/IP» (ident): session_id, ip, user_id по числу и username.
$identCases = array(
    "O'Brien; union" => array(1), "s'q; x" => array(2), "'q;" => array(2), 'MXL' => array(1, 6),
    '%' => array(4, 6), '_' => array(3, 6), '\\' => array(5, 6), 's_' => array(3), 's%' => array(4),
    'ipC' => array(3), 'nomatch' => array(), '999999999' => array(),
);
$userNames = array(1 => "Mxl O'Brien; union", 2 => 'mxl%\\_z');
$dropUsers = function () use ($modx, $userNames) {
    // Без каскада remove(): у тестового пользователя нет профиля и групп.
    $modx->removeCollection('modUser', array('username:IN' => array_values($userNames)));
};
$dropUsers();
$uids = array();
foreach ($userNames as $k => $name) {
    $u = $modx->newObject('modUser', array('username' => $name));
    $u->save();
    $uids[$k] = (int) $u->get('id');
}
$identCases[(string) $uids[1]] = array(1);

$seed = function () use ($modx, $rows, $ts, $day, $uids) {
    $modx->removeCollection('mxLoggerLog', array('createdon:>=' => strtotime($day['date_from']), 'createdon:<=' => strtotime($day['date_to'])));
    $ids = array();
    foreach ($rows as $i => $r) {
        $o = $modx->newObject('mxLoggerLog', array(
            'message' => $r[0], 'class' => $r[1], 'function' => $r[2], 'file' => $r[3], 'line' => $r[4],
            'session_id' => $r[5], 'ip' => $r[6], 'user_id' => $r[7] ? $uids[$r[7]] : 0,
            'level' => 'info', 'tags' => ',mxltest,', 'createdon' => $ts,
        ));
        $o->save();
        $ids[$o->get('id')] = $i + 1;
    }
    return $ids;
};
$fetch = function ($criteria) use ($modx, &$ids) {
    $out = array();
    foreach ($modx->getIterator('mxLoggerLog', $criteria) as $o) {
        $out[] = $ids[$o->get('id')];
    }
    sort($out);
    return $out;
};

$fail = 0;
$ids = $seed();
$runs = array();
foreach ($cases as $q => $expected) {
    $runs[] = array($q, array('query' => $q), $expected);
}
foreach ($identCases as $q => $expected) {
    $runs[] = array('ident ' . $q, array('ident' => (string) $q), $expected);
}
foreach ($runs as $run) {
    list($q, $props, $expected) = $run;
    $props = array_merge($day, $props);
    ob_start();
    $where = mxLoggerLogFilters::build($modx, $props);
    $c = $modx->newQuery('mxLoggerLog');
    $c->where($where);
    $found = $fetch($c);
    $total = (int) $modx->getCount('mxLoggerLog', $where);
    $proc = new $clearClass($modx, $props);
    $res = $proc->process();
    $removed = (int) $res['object']['removed'];
    $left = $fetch(array('createdon' => $ts));
    $log = trim(ob_get_clean());
    $ok = $found === $expected && $total === count($expected) && $removed === count($expected)
        && $left === array_values(array_diff($all, $expected)) && $log === '';
    $fail += $ok ? 0 : 1;
    printf("%-4s %-36s found=%s count=%d removed=%d%s\n", $ok ? 'ok' : 'FAIL', mb_substr($q, 0, 36), json_encode($found), $total, $removed, $log !== '' ? "\n     " . mb_substr($log, 0, 300) : '');
    $ids = $seed();
}
$modx->removeCollection('mxLoggerLog', array('createdon' => $ts));
$dropUsers();
echo ($fail ? "FAILED: $fail" : 'OK') . ' of ' . count($runs) . "\n";
exit($fail ? 1 : 0);
