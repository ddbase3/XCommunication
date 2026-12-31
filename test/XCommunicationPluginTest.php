<?php declare(strict_types=1);

namespace Base3\XCommunication\Test;

use Base3\Core\PluginClassMap;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CredentialFoundation\Api\IOAuth2Provider;
use Base3\XCommunication\Service\XApiClient;
use Base3\XCommunication\Service\XPublisher;
use Base3\XCommunication\XCommunicationPlugin;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class XCommunicationPluginTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testDiscoveredOAuthProviderUsesRegisteredPublishingClient(): void {
		$core = getenv('BASE3_TEST_CORE') ?: dirname((string) getenv('BASE3_TEST_COREFOUNDATION')) . '/Core';
		require_once $core . '/src/ServiceLocator.php';
		require_once $core . '/src/PluginClassMap.php';

		$directory = sys_get_temp_dir() . '/base3-x-classmap-' . bin2hex(random_bytes(8));
		mkdir($directory, 0700);
		if (!defined('DIR_TMP')) define('DIR_TMP', $directory . DIRECTORY_SEPARATOR);
		try {
			$container = new ServiceLocator();
			$registry = $this->createStub(IModuleRegistry::class);
			$registry->method('getModuleNames')->willReturn(['XCommunication']);
			$registry->method('requireModulePath')->willReturn(dirname(__DIR__));
			$container->set(IModuleRegistry::class, $registry, IContainer::SHARED);
			$history = [];
			$http = new MockHandler([new Response(200, [], '{"data":{"id":"1234567890123456789","username":"example"}}')]);
			$stack = HandlerStack::create($http);
			$stack->push(Middleware::history($history));
			$api = new XApiClient(new Client(['handler' => $stack]));
			$container->set(XApiClient::class, $api, IContainer::SHARED);
			(new XCommunicationPlugin($container))->init();

			// Use the real framework's discovery and constructor recipes, with isolated cache files.
			$map = new class($container, $directory) extends PluginClassMap {
				public function __construct(IContainer $container, string $directory) {
					parent::__construct($container, ['XCommunication']);
					$this->classMapFile = $directory . '/classmap.php';
					$this->ctorCacheFile = $directory . '/ctorcache.php';
				}
			};
			$providers = $map->getInstancesByInterface(IOAuth2Provider::class);
			self::assertCount(1, $providers);
			$provider = $providers[0];
			self::assertSame('x', $provider->getId());
			self::assertSame('1234567890123456789', $provider->verifyIdentity('example', 'test-token'));
			self::assertCount(1, $history);
			self::assertSame('Bearer test-token', $history[0]['request']->getHeaderLine('Authorization'));
			self::assertSame('/2/users/me', $history[0]['request']->getUri()->getPath());
			self::assertSame($api, $container->get(XApiClient::class));
			self::assertInstanceOf(XPublisher::class, $container->get(XPublisher::class));
			self::assertSame($container->get(XPublisher::class), $container->get(XPublisher::class));
		} finally {
			foreach (glob($directory . '/*') ?: [] as $file) unlink($file);
			rmdir($directory);
		}
	}
}
