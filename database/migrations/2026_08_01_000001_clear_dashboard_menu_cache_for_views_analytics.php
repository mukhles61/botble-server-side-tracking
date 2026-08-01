<?php

use Botble\Base\Facades\DashboardMenu;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        // This install caches the built admin menu per user
        // (cache_admin_menu_enable) -- the new Views Analytics item is
        // invisible to already-cached users without this.
        DashboardMenu::clearCaches();
    }

    public function down(): void
    {
        DashboardMenu::clearCaches();
    }
};
