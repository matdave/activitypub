<?php

/**
 * Writes the `activitypub.lit` setting on install (a cache-bust marker for
 * the manager assets).
 *
 * No `use` statements: GPM's packing strips them with a dollar-anchored
 * regex PCRE does not match before a `\r`, so a CRLF script would keep them
 * inside the packed wrapper and fatal the install — the classes are
 * qualified instead.
 */

return new class() {
    protected \MODX\Revolution\modX $modx;
    protected $action;
    public function __invoke(\MODX\Revolution\modX $modx, $action)
    {
        $this->modx = $modx;
        $this->action = $action;
        $this->run();
        return true;
    }

    private function run(): void
    {
        $setting = $this->modx->getObject(\MODX\Revolution\modSystemSetting::class, ['key' => 'activitypub.lit']);
        if (!$setting) {
            $setting = $this->modx->newObject(\MODX\Revolution\modSystemSetting::class);
            $setting->set('key', 'activitypub.lit');
            $setting->set('namespace', 'activitypub');
            $setting->set('xtype', 'textfield');
            $setting->set('area', 'activitypub');
            $setting->set('editedon', time());
            $setting->set('editedby', 0);
        }
        $setting->set('value', time());
        $setting->save();
    }
};