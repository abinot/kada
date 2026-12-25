<?php

use App\Core\Plugins\PluginHooks;
use Plugins\Notifications\Main;

app(Main::class)->register(app(PluginHooks::class));
