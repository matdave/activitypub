<?php

/**
 * Creates the `activitypub.secret_key` system setting on install and upgrade.
 *
 * The key encrypts the linked-account tokens at rest (Utils\SecretBox): 32
 * random bytes, base64-encoded. It is deliberately NOT a declared setting in
 * gpm.yaml, because a declared setting carries a package default and the
 * upgrade would overwrite an existing key — which would make every stored
 * credential undecryptable. This script only ever creates a missing or empty
 * value, and never logs the key itself.
 *
 * Uninstall leaves the key in place: the rows it decrypts may outlive the
 * package, and a reinstall must keep them readable.
 *
 * No `use` statements: GPM's packing strips them with a dollar-anchored
 * regex PCRE does not match before a `\r`, so a CRLF script would keep them
 * inside the packed wrapper and fatal the install — the classes are
 * qualified instead.
 */

return new class() {
    private const SETTING_KEY = 'activitypub.secret_key';
    private const NAMESPACE = 'activitypub';
    private const AREA = 'config';
    private const KEY_BYTES = 32;

    public function __invoke(\MODX\Revolution\modX $modx, int $action, array $options = [], array $object = [])
    {
        if ($action === (int)\xPDO\Transport\xPDOTransport::ACTION_UNINSTALL) {
            return true;
        }

        try {
            $this->ensureKey($modx);
        } catch (\Throwable) {
            // never include an exception message here: it could carry SQL values
            $modx->log(
                \MODX\Revolution\modX::LOG_LEVEL_WARN,
                'ActivityPub: the credential encryption key could not be provisioned.'
            );
        }

        return true;
    }

    private function ensureKey(\MODX\Revolution\modX $modx): void
    {
        $setting = $modx->getObject(
            \MODX\Revolution\modSystemSetting::class,
            ['key' => self::SETTING_KEY]
        );

        if ($setting && trim((string)$setting->get('value')) !== '') {
            // an existing key is never replaced: stored tokens depend on it
            return;
        }

        if (!$setting) {
            $setting = $modx->newObject(\MODX\Revolution\modSystemSetting::class);
        }
        if (!$setting) {
            $modx->log(
                \MODX\Revolution\modX::LOG_LEVEL_WARN,
                'ActivityPub: unable to create the ' . self::SETTING_KEY . ' setting, linked-account tokens cannot be stored.'
            );
            return;
        }

        $setting->set('key', self::SETTING_KEY);
        $setting->set('namespace', self::NAMESPACE);
        $setting->set('area', self::AREA);
        $setting->set('xtype', 'textfield');
        $setting->set('value', base64_encode(random_bytes(self::KEY_BYTES)));
        $setting->set('editedon', time());
        $setting->set('editedby', 0);

        if (!$setting->save()) {
            $modx->log(
                \MODX\Revolution\modX::LOG_LEVEL_WARN,
                'ActivityPub: unable to save the ' . self::SETTING_KEY . ' setting, linked-account tokens cannot be stored.'
            );
        }
    }
};
