<?php
/**
 * Версии 1.2.0–1.3.3 по ошибке везли в пакете ключ standalone-просмотрщика со
 * стенда сборки — одинаковый на всех сайтах и доступный любому, кто скачал пакет.
 * При установке/обновлении удаляем только этот ключ (сверка по sha256); свой
 * ключ сайта не трогаем.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */
$action = isset($options[xPDOTransport::PACKAGE_ACTION]) ? $options[xPDOTransport::PACKAGE_ACTION] : null;
if ($transport->xpdo && in_array($action, array(xPDOTransport::ACTION_INSTALL, xPDOTransport::ACTION_UPGRADE), true)) {
    $file = MODX_CORE_PATH . 'components/mxlogger/standalone.key';
    $leaked = 'fbe275d78bb43c5ac9f0d43fa9e7a0f01d62d99daf6af31cabb249d420be9bbe';
    if (is_file($file) && hash('sha256', trim((string) file_get_contents($file))) === $leaked) {
        $removed = @unlink($file);
        $transport->xpdo->log(
            $removed ? xPDO::LOG_LEVEL_WARN : xPDO::LOG_LEVEL_ERROR,
            $removed
                ? 'mxLogger: удалён общий ключ standalone.key из прошлых версий пакета — задайте свой ключ, если нужен веб-доступ к просмотрщику.'
                : 'mxLogger: не удалось удалить общий ключ ' . $file . ' из прошлых версий пакета — удалите его вручную.'
        );
    }
}
return true;
