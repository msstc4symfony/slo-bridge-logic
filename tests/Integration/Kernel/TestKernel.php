<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Integration\Kernel;

use Msstc4Symfony\LogicBundle\LogicBundle;
use Msstc4Symfony\MetricsBridgeLogic\MetricsBridgeLogicBundle;
use Msstc4Symfony\MetricsBundle\Application\Port\MetricRecorderInterface;
use Msstc4Symfony\MetricsBundle\MetricsBundle;
use Msstc4Symfony\SloBridgeLogic\SloBridgeLogicBundle;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\CheckoutAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RecordingMetricRecorder;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\UnreachableStorage;
use Msstc4Symfony\SloBundle\Application\Discovery\PointTag;
use Msstc4Symfony\SloBundle\SloBundle;
use Override;
use Prometheus\Storage\Adapter;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(
        string $environment,
        bool $debug,
        private readonly bool $metricsBridgeAfterSlo = false,
        private readonly bool $unreachableStorage = false,
    ) {
        parent::__construct($environment, $debug);
    }

    // Per process: parallel PHPUnit runs must not wipe each other's container.
    public static function cacheRoot(): string
    {
        return sys_get_temp_dir() . '/msstc4symfony-slo-bridge-logic-test-' . getmypid();
    }

    #[Override]
    public function registerBundles(): iterable
    {
        $metricsBridge = class_exists(MetricsBridgeLogicBundle::class) ? [new MetricsBridgeLogicBundle()] : [];

        return [
            new FrameworkBundle(),
            new MonologBundle(),
            new MetricsBundle(),
            ...$this->metricsBridgeAfterSlo ? [] : $metricsBridge,
            new SloBundle(),
            new LogicBundle(),
            new SloBridgeLogicBundle(),
            ...$this->metricsBridgeAfterSlo ? $metricsBridge : [],
        ];
    }

    #[Override]
    public function getCacheDir(): string
    {
        return self::cacheRoot() . '/cache/' . $this->environment . '-' . $this->variant();
    }

    #[Override]
    public function getLogDir(): string
    {
        return self::cacheRoot() . '/log';
    }

    // Each variant compiles a different container; one class name for all would reuse the first one loaded.
    #[Override]
    protected function getContainerClass(): string
    {
        return parent::getContainerClass() . ucfirst($this->variant());
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'http_method_override' => false,
            'test' => true,
            // The php_errors logger installs a global handler that outlives the kernel and trips failOnRisky.
            'php_errors' => ['log' => false],
        ]);
        $container->extension('monolog', ['handlers' => ['main' => ['type' => 'test']]]);
        $container->extension('msstc4symfony_metrics', [
            'storage' => ['dsn' => 'inmemory://'],
            'application_name' => 'shop',
            'component_name' => 'api',
        ]);

        $services = $container->services();
        if ($this->unreachableStorage) {
            // Below metrics-bundle's own guard, so its recorder and logging behave as in production.
            $services->set(Adapter::class, UnreachableStorage::class);
        } else {
            $services->set(RecordingMetricRecorder::class)->public();
            $services->alias(MetricRecorderInterface::class, RecordingMetricRecorder::class);
        }
        // Resource loading with autoconfiguration, as applications register their Actions.
        $defaults = $services->defaults()->autowire()->autoconfigure()->public();
        $defaults->load('Msstc4Symfony\SloBridgeLogic\Test\Fixtures\\', \dirname(__DIR__, 2) . '/Fixtures/*Action.php');
        // An application-chosen point id: the bridge leaves the service alone and measures under this id.
        $defaults->set(CheckoutAction::class)->tag(PointTag::TAG, ['type' => 'logic_action', 'id' => 'checkout']);
    }

    /**
     * @return non-empty-string
     */
    private function variant(): string
    {
        return ($this->metricsBridgeAfterSlo ? 'bridgeAfterSlo' : 'bridgeBeforeSlo') . ($this->unreachableStorage ? 'Unreachable' : '');
    }
}
