<?php

/**
 * @file plugins/generic/medra/MedraEncryptPasswordMigration.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class MedraEncryptPasswordMigration
 *
 * @brief Encrypt mEDRA passwords saved before the plugin encrypted them.
 */

namespace APP\plugins\generic\medra;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PKP\db\DAORegistry;
use PKP\install\DowngradeNotSupportedException;
use PKP\plugins\PluginSettingsDAO;

class MedraEncryptPasswordMigration extends Migration
{
    /**
     * Run the migration.
     */
    public function up(): void
    {
        $rows = DB::table('plugin_settings')
            ->where('plugin_name', 'medraplugin')
            ->where('setting_name', 'password')
            ->whereNotNull('setting_value')
            ->where('setting_value', '<>', '')
            ->get(['context_id', 'setting_value']);

        /** @var PluginSettingsDAO $pluginSettingsDao */
        $pluginSettingsDao = DAORegistry::getDAO('PluginSettingsDAO');
        foreach ($rows as $row) {
            try {
                Crypt::decrypt($row->setting_value);
                continue;
            } catch (DecryptException) {
                // Saved as plain text
            }

            $pluginSettingsDao->updateSetting($row->context_id, 'medraplugin', 'password', Crypt::encrypt($row->setting_value), 'string');
        }
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        throw new DowngradeNotSupportedException();
    }
}
