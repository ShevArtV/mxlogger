<?php
/**
 * Очистка журнала. Уважает текущие фильтры грида, если они переданы:
 *   tags (tag), tags_match, level, process_uid, user_id, class,
 *   date_from, date_to, query, ident.
 * Набор условий строится тем же построителем, что и выборка грида
 * (mxLoggerLogFilters) — поэтому очистка по фильтру удаляет ровно то,
 * что в гриде видно. Без фильтров — очищает весь журнал.
 *
 * @package mxlogger
 * @subpackage processors
 */
require_once dirname(__FILE__) . '/filters.php';

class mxLoggerLogClearProcessor extends modProcessor
{
    public $languageTopics = array('mxlogger:default');
    /** Очистка журнала — право управления, а не просмотра. */
    public $permission = 'mxlogger_manage';

    // Базовый modProcessor::checkPermissions() — return true; свойство $permission
    // само по себе ничего не проверяет, в отличие от modObjectProcessor.
    public function checkPermissions()
    {
        return $this->modx->hasPermission($this->permission);
    }

    public function process()
    {
        $where = mxLoggerLogFilters::build($this->modx, $this->getProperties());

        if (empty($where)) {
            // Полная очистка — быстрее прямым DELETE без выборки.
            $removed = $this->modx->exec('DELETE FROM ' . $this->modx->getTableName('mxLoggerLog'));
            $removed = ($removed === false) ? 0 : (int) $removed;
        } else {
            // Не removeCollection: тот выполняет toSQL(), где xPDO 2 подставляет
            // значения цепочкой замен «:N» — значение с «:1» портит соседние условия.
            $q = $this->modx->newQuery('mxLoggerLog');
            $q->command('DELETE');
            $q->where($where);
            $removed = ($q->prepare() && $q->stmt->execute()) ? $q->stmt->rowCount() : 0;
        }

        return $this->success(
            $this->modx->lexicon('mxlogger_log_cleared', array('count' => $removed)),
            array('removed' => $removed)
        );
    }
}

return 'mxLoggerLogClearProcessor';
