<?php

namespace BitApps\Social\HTTP\Controllers;

use BitApps\Social\Config;
use BitApps\Social\Deps\BitApps\WPKit\Http\Request\Request;
use BitApps\Social\Deps\BitApps\WPKit\Http\Response;
use BitApps\Social\Deps\BitApps\WPTelemetry\Telemetry\Telemetry;
use BitApps\Social\Utils\OldProTelemetry;

final class PluginImprovementController
{
    public function getData()
    {
        return Response::success([
            'allowTracking' => (bool) Config::getOption('allow_tracking'),
            'dataWeCollect' => Telemetry::report()->dataWeCollect(),
            // An old Pro version sends its own reports. The frontend hides the Free consent.
            'oldProActive' => OldProTelemetry::isActive(),
        ]);
    }

    public function createOrUpdate(Request $request)
    {
        $validatedData = (object) $request->validate([
            'allowTracking' => ['required', 'boolean'],
        ]);

        // Plugin::initTelemetry() does not configure the library in development mode.
        if (Config::getEnv('DEV')) {
            return Response::error(__('Telemetry is off in development mode.', 'bit-social'));
        }

        // Plugin::initTelemetry() does not start Free telemetry while an old Pro version is active.
        // A Free choice cannot change the old Pro reports, so the plugin does not keep one.
        if (OldProTelemetry::isActive()) {
            return Response::error(__('Update Bit Social Pro to change this setting.', 'bit-social'));
        }

        if ($validatedData->allowTracking) {
            Telemetry::report()->trackingOptIn('settings');
        } else {
            Telemetry::report()->trackingOptOut();
        }

        return Response::success([
            'allowTracking' => $validatedData->allowTracking,
        ]);
    }
}
