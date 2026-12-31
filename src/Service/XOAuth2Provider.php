<?php declare(strict_types=1);

namespace Base3\XCommunication\Service;

use Base3\CredentialFoundation\Api\IOAuth2Provider;
use Base3\CredentialFoundation\Dto\OAuth2ProviderDefinition;

final class XOAuth2Provider implements IOAuth2Provider {
	public function __construct(private readonly XPublisher $publisher) {}
	public static function getName(): string { return 'xoauth2provider'; }
	public function getId(): string { return 'x'; }
	public function getDefinition(): OAuth2ProviderDefinition {
		return new OAuth2ProviderDefinition('https://x.com/i/oauth2/authorize','https://api.x.com/2/oauth2/token',
			['tweet.read','tweet.write','users.read','media','offline.access'], 'https://api.x.com/2/oauth2/revoke');
	}
	public function verifyIdentity(string $handle, #[\SensitiveParameter] string $token): string {
		return $this->publisher->verifyConnection($handle,$token)->externalId;
	}
}
