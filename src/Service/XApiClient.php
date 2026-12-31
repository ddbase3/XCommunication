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

namespace Base3\XCommunication\Service;

use Base3\XCommunication\Dto\XApiResponse;
use Base3\XCommunication\Dto\XOAuthCredentials;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/** Fixed HTTPS API origin, no redirects, retries or request/response logging. */
final class XApiClient {
	public function __construct(private readonly ClientInterface $http) {}

	public function request(string $method, string $path, XOAuthCredentials $credentials, array $options = []): XApiResponse {
		return $this->send($method, $path, $options, 'Bearer ' . $credentials->token());
	}

	/** Read the user represented by a newly issued token, before a stable ID is known. */
	public function currentUser(#[\SensitiveParameter] string $token): XApiResponse {
		return $this->send('GET', '/users/me', ['query' => ['user.fields' => 'id,username']], 'Bearer ' . $token);
	}

	private function send(string $method, string $path, #[\SensitiveParameter] array $options, #[\SensitiveParameter] string $authorization): XApiResponse {
		$status = null;
		$phase = 'request';
		try {
			$response = $this->http->request($method, 'https://api.x.com/2' . $path, array_merge($options, [
				'headers' => ['Authorization' => $authorization, 'Accept' => 'application/json'],
				'http_errors' => false, 'allow_redirects' => false, 'verify' => true,
				'connect_timeout' => 10, 'timeout' => 30, 'debug' => false
			]));
			$status = $response->getStatusCode();
			$phase = 'body';
			$body = $response->getBody()->read(2097153);
			$phase = 'decode';
			$payload = strlen($body) <= 2097152 ? json_decode($body, true, 64, JSON_BIGINT_AS_STRING) : null;
			return new XApiResponse($status, is_array($payload) ? $payload : null);
		} catch (Throwable $e) {
			return new XApiResponse($status, null, $this->failureCode($phase, $e));
		}
	}

	/** Technical diagnostic only: no message, request, response, full path or trace. */
	private function failureCode(string $phase, Throwable $e): string {
		// Guzzle may wrap the original PHP exception. Follow the cause without retaining it.
		for ($depth = 0; $depth < 8; $depth++) {
			if ($e instanceof ConnectException || $e instanceof RequestException) {
				$errno = $e->getHandlerContext()['errno'] ?? null;
				if (is_int($errno) && $errno > 0 && $errno <= 999) {
					return $phase . '_curl_' . $errno;
				}
			}
			if ($e->getPrevious() === null) break;
			$e = $e->getPrevious();
		}
		// A PHP/Guzzle failure without a transport errno needs the precise source location.
		// Use only short class/file names consisting of identifier characters.
		$type = strtolower((new \ReflectionClass($e))->getShortName());
		$file = strtolower(pathinfo($e->getFile(), PATHINFO_FILENAME));
		$type = preg_match('/^[a-z0-9_]{1,28}$/D', $type) ? $type : 'exception';
		$file = preg_match('/^[a-z0-9_]{1,24}$/D', $file) ? $file : 'source';
		return $phase . '_' . $type . '_' . $file . '_' . $e->getLine();
	}
}
