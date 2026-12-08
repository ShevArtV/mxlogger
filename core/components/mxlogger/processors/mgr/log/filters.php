<?php
/**
 * Общий построитель условий фильтрации логов для грида.
 * Используется и в getlist (выборка), и в clear (очистка), чтобы фильтры
 * очистки гарантированно совпадали с тем, что видно в гриде.
 *
 * Условия по колонкам — ключами xPDO ('col:LIKE' => value): имя колонки
 * экранируется, значение уходит привязкой. Сырые фрагменты — только с
 * цифрами или тэгами, нормализованными до [a-z0-9].
 *
 * @package mxlogger
 * @subpackage processors
 */
require_once dirname(__FILE__) . '/tagfilter.php';

class mxLoggerLogFilters
{
    /**
     * Построить массив условий ($where) по свойствам процессора.
     * Формат совместим с xPDOQuery::where().
     *
     * @param modX  $modx
     * @param array $p Свойства процессора (getProperties()).
     * @return array
     */
    public static function build(modX $modx, array $p)
    {
        $where = array();

        $clause = mxLoggerLogTagFilter::clause(
            $modx,
            self::raw($p, 'tags', self::raw($p, 'tag')),
            self::raw($p, 'tags_match', 'any')
        );
        if ($clause !== '') {
            $where[] = $clause;
        }

        $level = self::val($p, 'level');
        if ($level !== '') {
            $where['level'] = $level;
        }

        $processUid = self::val($p, 'process_uid');
        if ($processUid !== '') {
            $where['process_uid'] = $processUid;
        }

        $userId = self::raw($p, 'user_id');
        if ($userId !== null && $userId !== '') {
            $where['user_id'] = (int) $userId;
        }

        $class = self::val($p, 'class');
        if ($class !== '') {
            $where['class:LIKE'] = '%' . self::escapeLike($class) . '%';
        }

        $dateFrom = self::val($p, 'date_from');
        if ($dateFrom !== '' && ($tsFrom = strtotime($dateFrom))) {
            $where['createdon:>='] = $tsFrom;
        }
        $dateTo = self::val($p, 'date_to');
        if ($dateTo !== '' && ($tsTo = strtotime($dateTo))) {
            $where['createdon:<='] = $tsTo;
        }

        $query = self::val($p, 'query');
        if ($query !== '') {
            $where[] = self::search($query);
        }

        // Пользователь / сессия / ip — отдельной группой (AND к остальным):
        // session_id, ip, user_id по числу и по username. Пользователи по имени
        // выбираются отдельным запросом — подзапрос в where был бы сырой строкой.
        $ident = self::val($p, 'ident');
        if ($ident !== '') {
            $like = '%' . self::escapeLike($ident) . '%';
            $or = array('session_id:LIKE' => $like, 'OR:ip:LIKE' => $like);
            $users = $modx->newQuery('modUser', array('username:LIKE' => $like));
            $users->select('id');
            $ids = ($users->prepare() && $users->stmt->execute()) ? $users->stmt->fetchAll(PDO::FETCH_COLUMN) : array();
            if (ctype_digit($ident)) {
                $ids[] = $ident;
            }
            if ($ids) {
                $or['OR:user_id:IN'] = array_map('intval', $ids);
            }
            $where[] = $or;
        }

        return $where;
    }

    /**
     * Есть ли хотя бы один активный фильтр (т.е. очистка будет не полной).
     *
     * @param modX  $modx
     * @param array $p
     * @return bool
     */
    public static function hasAny(modX $modx, array $p)
    {
        return self::build($modx, $p) !== array();
    }

    /**
     * Поиск по тексту: сообщение, класс, метод, файл, строка и склеенные формы
     * из грида «class::function» и «file:line». Склейки разложены на условия по
     * колонкам: в имени класса и номере строки двоеточий нет, поэтому разделитель
     * однозначно находится по первому (class::function) и последнему (file:line)
     * двоеточию запроса. Группа начинается с условия без «OR:» — к остальным
     * фильтрам она присоединяется через AND.
     */
    private static function search($q)
    {
        $like = '%' . self::escapeLike($q) . '%';
        $or = array(
            'message:LIKE' => $like,
            'OR:class:LIKE' => $like,
            'OR:function:LIKE' => $like,
            'OR:file:LIKE' => $like,
        );
        if (ctype_digit($q)) {
            $or[] = array('OR:line:IS NOT' => null, "CAST(`line` AS CHAR) LIKE '%{$q}%'");
        }
        $pos = strpos($q, ':');
        if ($pos === false) {
            return $or;
        }

        $head = (string) substr($q, 0, $pos);
        $rest = (string) substr($q, $pos);
        $class = $function = null;
        if (strpos($rest, '::') === 0) {
            list($class, $function) = array($head, (string) substr($rest, 2));
        } elseif ($rest === ':') {
            list($class, $function) = array($head, '');
        } elseif ($head === '') {
            list($class, $function) = array('', (string) substr($rest, 1));
        }
        if ($class !== null) {
            $or[] = array(
                'OR:class:LIKE' => '%' . self::escapeLike($class),
                'AND:function:LIKE' => self::escapeLike($function) . '%',
            );
        }

        $cut = strrpos($q, ':');
        $line = (string) substr($q, $cut + 1);
        if ($line === '' || ctype_digit($line)) {
            $or[] = array(
                'OR:file:LIKE' => '%' . self::escapeLike((string) substr($q, 0, $cut)),
                "CAST(`line` AS CHAR) LIKE '{$line}%'",
            );
        }

        return $or;
    }

    /** Экранировать служебные символы LIKE: \, % и _ ищутся буквально. */
    private static function escapeLike($s)
    {
        return addcslashes($s, '\\%_');
    }

    /** Значение свойства как обрезанная строка ('' если нет). */
    private static function val(array $p, $k)
    {
        return isset($p[$k]) ? trim((string) $p[$k]) : '';
    }

    /** Сырое значение свойства с дефолтом. */
    private static function raw(array $p, $k, $default = null)
    {
        return isset($p[$k]) ? $p[$k] : $default;
    }
}
