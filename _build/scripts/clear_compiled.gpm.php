<?php

/**
 * Clears the PHP-DI container compilation cache (var/compiled, the
 * di_compilation_path of config/settings.php) on install and upgrade — a
 * stale compiled container would keep serving the wiring of the previous
 * version after an upgrade.
 *
 * It runs as a scriptsAfter vehicle in both the transport and the GPM
 * context, and also on install (harmless there, and it self-heals a stale
 * directory left by a failed earlier attempt). The directory itself stays:
 * PHP-DI expects the compilation path to exist and refills it on the next
 * request.
 *
 * $action is the package action: 0 install, 1 upgrade, 2 uninstall.
 *
 * No `use` statements: GPM's packing strips them with a dollar-anchored
 * regex PCRE does not match before a `\r`, so a CRLF script would keep them
 * inside the packed wrapper and fatal the install — the classes are
 * qualified instead.
 */

return new class() {
    public function __invoke(\MODX\Revolution\modX $modx, int $action, array $options = [], array $object = [])
    {
        if ($action === (int)\xPDO\Transport\xPDOTransport::ACTION_UNINSTALL) {
            return true;
        }

        try {
            $corePath = $modx->getOption('activitypub.core_path', null,
                $modx->getOption('core_path', null, MODX_CORE_PATH) . 'components/activitypub/');
            $compiled = $corePath . 'var/compiled';
            if (!is_dir($compiled)) {
                return true;
            }

            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($compiled, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            $removed = 0;
            foreach ($entries as $entry) {
                $path = $entry->getPathname();
                if ($entry->isDir() ? @rmdir($path) : @unlink($path)) {
                    $removed++;
                }
            }
            $modx->log(\MODX\Revolution\modX::LOG_LEVEL_INFO, 'ActivityPub: cleared the compiled DI container cache (' . $removed . ' file(s)) from ' . $compiled . '.');
        } catch (\Throwable $e) {
            $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to clear the compiled DI container cache: ' . $e->getMessage());
        }

        return true;
    }
};
