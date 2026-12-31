<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of XCommunication for BASE3 Framework.
 *
 * XCommunication delivers communication posts to X.
 * Its publisher implements CommunicationFoundation contracts.
 * Provider-specific delivery uses the existing service APIs.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 ***********************************************************************/

namespace Base3\XCommunication;

use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\XCommunication\Service\XApiClient;
use Base3\XCommunication\Service\XPublisher;
use GuzzleHttp\Client;

final class XCommunicationPlugin implements IPlugin {
	public function __construct(private readonly IContainer $container) {}
	public static function getName(): string { return 'xcommunicationplugin'; }
	public function init() {
		$this->container
			->set(self::getName(), $this, IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(XApiClient::class, fn() => new XApiClient(new Client()), IContainer::SHARED | IContainer::NOOVERWRITE)
			// XOAuth2Provider is discovered by classmap and needs the real publisher.
			->set(XPublisher::class, fn($c) => new XPublisher($c->get(XApiClient::class)), IContainer::SHARED | IContainer::NOOVERWRITE);
	}
}
