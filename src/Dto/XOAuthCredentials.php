<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of XCommunication for BASE3 Framework.
 *
 * XCommunication delivers communication posts to Tumblr.
 * Its publisher implements CommunicationFoundation contracts.
 * Provider-specific delivery uses the existing service APIs.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 ***********************************************************************/

namespace Base3\XCommunication\Dto;

use Base3\CommunicationFoundation\Api\IPublishingCredentials;
use RuntimeException;

/** Per-operation user access token; never persist or expose this object. */
final class XOAuthCredentials implements IPublishingCredentials {
	public function __construct(
		public readonly string $handle,
		public readonly string $userId,
		#[\SensitiveParameter] private readonly string $accessToken
	) {
		if (!preg_match('/^[A-Za-z0-9_]{1,15}$/D', $handle)
			|| !preg_match('/^[1-9][0-9]{0,19}$/D', $userId)
			|| $accessToken === '' || preg_match('/[\x00-\x20\x7f]/', $accessToken)) {
			throw new RuntimeException('publishing_x_invalid_credentials');
		}
	}
	public function getPlatform(): string { return 'x'; }
	public function token(): string { return $this->accessToken; }
	public function __debugInfo(): array { return ['platform' => 'x', 'handle' => $this->handle]; }
	public function __serialize(): array { throw new \LogicException('Credentials are not serializable.'); }
	public function __unserialize(array $data): void { throw new \LogicException('Credentials are not serializable.'); }
}
