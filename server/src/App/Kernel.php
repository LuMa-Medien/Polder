<?php

declare(strict_types=1);

namespace Polder\App;

use DI\Container;
use DI\ContainerBuilder;
use Polder\Config\Config;

/**
 * Baut den DI-Container aus config/services.php. Gemeinsam für API, Worker und CLI.
 */
final class Kernel
{
    private static ?Container $container = null;

    public static function container(?Config $config = null): Container
    {
        if (self::$container === null || $config !== null) {
            $config ??= Config::load();
            $builder = new ContainerBuilder();
            $builder->useAutowiring(true);
            $builder->addDefinitions([Config::class => $config]);
            $builder->addDefinitions(dirname(__DIR__, 2) . '/config/services.php');
            self::$container = $builder->build();
            \Polder\I18n\Translator::setDefault($config->get('DEFAULT_LOCALE'));
            if ($config->get('SETTINGS_OVERLAY', '1') !== '0') {
                self::applySettings(self::$container);
            }
            // Schwere Werkzeuge (vips/ffmpeg/dcraw) systemweit nacheinander: Sperrdatei im Spool-Wurzelverzeichnis
            \Polder\Media\ExternalTool::configure(
                $config->get('MEDIA_TOOL_SANDBOX', 'none') ?? 'none',
                $config->get('SPOOL_DIR') === null ? null : $config->path('SPOOL_DIR') . '/.media-tools.lock',
            );
        }
        return self::$container;
    }

    /**
     * Einstellungen aus der Verwaltung (Datenbank) über die Konfiguration legen. Ohne Datenbank (Installation,
     * key:generate, db:migrate vor der ersten Migration) bleibt es bei polder.env.
     */
    public static function applySettings(Container $container): void
    {
        try {
            $values = $container->get(\Polder\Setup\InstanceSettings::class)->all(\Polder\Settings\SettingsRegistry::keys());
            $container->get(Config::class)->applyOverrides($values);
            \Polder\I18n\Translator::setDefault($container->get(Config::class)->get('DEFAULT_LOCALE'));
        } catch (\Throwable) {
            // Datenbank noch nicht erreichbar/migriert: Werte aus polder.env
        }
    }

    public static function reset(): void
    {
        self::$container = null;
    }
}
