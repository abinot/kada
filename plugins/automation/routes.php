<?php

use App\Core\Plugins\PluginHooks;
use Plugins\Automation\AutomationTable;
use Plugins\Automation\Main;

app()->scoped(AutomationTable::class);
app(Main::class)->register(app(PluginHooks::class));
