<?php declare(strict_types=1);

namespace Base3\XCommunication\Test;

use Base3\CommunicationFoundation\Api\ICommunicationPublishResult;
use Base3\CommunicationFoundation\Dto\PublishingTarget;
use Base3\CommunicationFoundation\Exception\CommunicationPublishException;
use Base3\CommunicationFoundation\Exception\CommunicationValidationException;
use Base3\CommunicationFoundation\Model\CommunicationPost;
use Base3\CommunicationFoundation\Model\CommunicationPostMedia;
use Base3\CommunicationFoundation\Model\CommunicationPublishRequest;
use Base3\XCommunication\Dto\XOAuthCredentials;
use Base3\XCommunication\Service\XApiClient;
use Base3\XCommunication\Service\XOAuth2Provider;
use Base3\XCommunication\Service\XPublisher;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\StreamInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class XPublisherTest extends TestCase {
	private MockHandler $mock;
	private array $history = [];
	private XApiClient $api;
	private XPublisher $publisher;
	private XOAuthCredentials $credentials;
	private string $file;
	private PublishingTarget $target;

	protected function setUp(): void {
		$this->mock = new MockHandler();
		$stack = HandlerStack::create($this->mock);
		$stack->push(Middleware::history($this->history));
		$this->api = new XApiClient(new Client(['handler' => $stack]));
		$this->publisher = new XPublisher($this->api);
		$this->credentials = new XOAuthCredentials('example', '1234567890123456789', 'access-secret');
		$this->target = new PublishingTarget('x', $this->credentials->userId, 'example');
		$this->file = tempnam(sys_get_temp_dir(), 'x-test-');
		file_put_contents($this->file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRfoAAAAASUVORK5CYII='));
	}

	protected function tearDown(): void { unlink($this->file); }
	private function response(int $status, array $data): Response {
		return new Response($status, ['Content-Type' => 'application/json'], json_encode(['data' => $data], JSON_THROW_ON_ERROR));
	}
	private function me(): Response { return $this->response(200, ['id' => $this->target->externalId, 'username' => 'example']); }
	private function request(?string $alt = null, string $caption = '🩰 Example'): CommunicationPublishRequest {
		return new CommunicationPublishRequest(new CommunicationPost(null, $caption, null, ['balletphotography','ballerina','ballet'],
			[new CommunicationPostMedia($this->file, 'image', 'image/png', null, $alt)]), $this->target);
	}

	public function testPublishRefreshAndDeleteExactIds(): void {
		$id = '837510051906355200';
		$media = '837510051906355201';
		$this->mock->append($this->me(), $this->response(200, ['id' => $media]),
			$this->response(200, ['id' => $media]), $this->response(201, ['id' => $id]));
		$result = $this->publisher->publish($this->request('Photo description'), $this->credentials);
		self::assertSame(ICommunicationPublishResult::SUCCEEDED, $result->getStatus());
		self::assertSame($id, $result->getExternalId());
		self::assertSame('https://x.com/example/status/' . $id, $result->getExternalUrl());
		self::assertSame(['/2/users/me','/2/media/upload','/2/media/metadata','/2/tweets'],
			array_map(fn($h) => $h['request']->getUri()->getPath(), $this->history));
		self::assertSame('Bearer access-secret', $this->history[1]['request']->getHeaderLine('Authorization'));
		$upload = json_decode((string)$this->history[1]['request']->getBody(), true);
		self::assertSame(file_get_contents($this->file), base64_decode($upload['media']));
		self::assertSame('tweet_image', $upload['media_category']);
		self::assertSame(['id' => $media, 'metadata' => ['alt_text' => ['text' => 'Photo description']]],
			json_decode((string)$this->history[2]['request']->getBody(), true));
		$create = json_decode((string)$this->history[3]['request']->getBody(), true);
		self::assertSame("🩰 Example\n\n#balletphotography #ballerina #ballet", $create['text']);
		self::assertSame([$media], $create['media']['media_ids']);
		$post = ['id' => $id, 'author_id' => $this->target->externalId];
		$this->mock->append($this->me(), $this->response(200, $post), $this->me(), $this->response(200, $post), $this->response(200, ['deleted' => true]));
		self::assertSame(ICommunicationPublishResult::SUCCEEDED, $this->publisher->getPost($this->target, $id, $this->credentials)->getStatus());
		self::assertSame(ICommunicationPublishResult::SUCCEEDED, $this->publisher->deletePost($this->target, $id, $this->credentials)->getStatus());
		self::assertSame('DELETE', $this->history[8]['request']->getMethod());
		self::assertSame('/2/tweets/' . $id, $this->history[8]['request']->getUri()->getPath());
	}

	public function testFailedUploadNeverCreatesPostAndUncertainCreateIsUnknown(): void {
		$this->mock->append($this->me(), new Response(429), $this->me(),
			$this->response(200, ['id' => '555']), new Response(500));
		self::assertSame(ICommunicationPublishResult::REJECTED, $this->publisher->publish($this->request(), $this->credentials)->getStatus());
		self::assertCount(2, $this->history);
		self::assertSame(ICommunicationPublishResult::UNKNOWN, $this->publisher->publish($this->request(), $this->credentials)->getStatus());
		self::assertCount(5, $this->history);
	}

	public function testForeignPostAndAccountCannotBeDeleted(): void {
		$this->mock->append($this->me(), $this->response(200, ['id' => '555', 'author_id' => '999']));
		self::assertSame(ICommunicationPublishResult::REJECTED, $this->publisher->deletePost($this->target, '555', $this->credentials)->getStatus());
		self::assertCount(2, $this->history);
		$this->mock->append($this->response(200, ['id' => '888', 'username' => 'example']));
		self::assertSame(ICommunicationPublishResult::REJECTED, $this->publisher->publish($this->request(), $this->credentials)->getStatus());
		self::assertCount(3, $this->history);
	}

	public function testAdvertisedAltTextLimitMatchesValidation(): void {
		$cap = $this->publisher->getCapabilities();
		self::assertSame(1000, $cap->textLimits['alt_text']);
		self::assertSame(280, $cap->combinedWeightedTextLimit);
		self::assertFalse($cap->mediaTitle);
		self::assertFalse($cap->language);
		$this->publisher->validate($this->request(str_repeat('🩰', 1000))->getPost());
		try {
			$this->publisher->publish($this->request(str_repeat('🩰', 1001)), $this->credentials);
			self::fail('Oversize alt text accepted.');
		} catch (CommunicationValidationException $e) {
			self::assertSame('publishing_alt_text_invalid', $e->getMessage());
			self::assertCount(0, $this->history);
		}
	}

	public function testOversizeTextRejectedBeforeAnyHttp(): void {
		try {
			$this->publisher->publish($this->request(null, str_repeat('🩰', 141)), $this->credentials);
			self::fail('Oversize text accepted.');
		} catch (CommunicationValidationException) {
			self::assertCount(0, $this->history);
		}
	}

	public function testProviderIdentityAndScopes(): void {
		$p = new XOAuth2Provider($this->publisher);
		self::assertSame('x',$p->getId());
		self::assertSame('https://api.x.com/2/oauth2/token',$p->getDefinition()->tokenUrl);
		self::assertSame(['tweet.read', 'tweet.write', 'users.read', 'media', 'offline.access'], $p->getDefinition()->scopes);
		$this->mock->append($this->me());
		self::assertSame($this->target->externalId,$p->verifyIdentity('EXAMPLE','access-secret'));
		self::assertCount(1, $this->history);
		$request = $this->history[0]['request'];
		self::assertSame('GET', $request->getMethod());
		self::assertSame('https', $request->getUri()->getScheme());
		self::assertSame('api.x.com', $request->getUri()->getHost());
		self::assertSame('/2/users/me', $request->getUri()->getPath());
		self::assertSame('user.fields=id,username', rawurldecode($request->getUri()->getQuery()));
		self::assertSame('Bearer access-secret', $request->getHeaderLine('Authorization'));
	}

	public static function identityFailures(): iterable {
		foreach ([400, 401, 402, 403, 429, 500, 503] as $status) {
			yield 'HTTP ' . $status => [new Response($status, [], '{"detail":"secret-provider-detail"}'), 'publishing_x_identity_http_' . $status];
		}
		$failure = new \RuntimeException('secret-transport-detail');
		yield 'transport' => [$failure, 'publishing_x_identity_request_runtimeexception_xpublishertest_' . $failure->getLine()];
		$request = new Request('GET', 'https://api.x.com/2/users/me', ['Authorization' => 'Bearer access-secret']);
		yield 'TLS error' => [new ConnectException('secret-transport-detail', $request, null, ['errno' => 60]), 'publishing_x_identity_request_curl_60'];
		yield 'transfer error' => [new RequestException('secret-transport-detail', $request, null, null, ['errno' => 56]), 'publishing_x_identity_request_curl_56'];
		$wrapped = new \RuntimeException('secret-wrapped-detail');
		yield 'wrapped PHP error' => [new RequestException('secret-transport-detail', $request, null, $wrapped), 'publishing_x_identity_request_runtimeexception_xpublishertest_' . $wrapped->getLine()];
		yield 'invalid JSON' => [new Response(200, [], 'invalid JSON'), 'publishing_x_identity_response_invalid'];
		yield 'errors with data' => [new Response(200, [], '{"data":{"id":"123","username":"example"},"errors":[{"detail":"secret-provider-detail"}]}'), 'publishing_x_identity_response_invalid'];
		yield 'missing id' => [new Response(200, [], '{"data":{"username":"example"}}'), 'publishing_x_identity_id_invalid'];
		yield 'numeric id' => [new Response(200, [], '{"data":{"id":123,"username":"example"}}'), 'publishing_x_identity_id_invalid'];
		yield 'missing username' => [new Response(200, [], '{"data":{"id":"123"}}'), 'publishing_x_identity_username_invalid'];
		yield 'invalid username' => [new Response(200, [], '{"data":{"id":"123","username":"@example"}}'), 'publishing_x_identity_username_invalid'];
		yield 'different account' => [new Response(200, [], '{"data":{"id":"123","username":"someone_else"}}'), 'publishing_x_identity_handle_mismatch'];
	}

	#[DataProvider('identityFailures')]
	public function testIdentityFailureIsReportedWithoutSecrets(Response|\RuntimeException $response, string $code): void {
		$this->mock->append($response);
		$p = new XOAuth2Provider($this->publisher);
		$this->expectException(CommunicationPublishException::class);
		$this->expectExceptionMessageMatches('/^' . preg_quote($code, '/') . '$/D');
		$p->verifyIdentity('example', 'access-secret');
	}

	public function testResponseBodyFailureHasItsOwnDiagnostic(): void {
		$failure = new \RuntimeException('secret-response-detail');
		$body = $this->createStub(StreamInterface::class);
		$body->method('read')->willThrowException($failure);
		$this->mock->append(new Response(200, [], $body));
		$p = new XOAuth2Provider($this->publisher);
		$this->expectException(CommunicationPublishException::class);
		$this->expectExceptionMessageMatches('/^publishing_x_identity_body_runtimeexception_xpublishertest_' . $failure->getLine() . '$/D');
		$p->verifyIdentity('example', 'access-secret');
	}

	public function testKnownHttpFailureSurvivesFailedBodyRead(): void {
		$body = $this->createStub(StreamInterface::class);
		$body->method('read')->willThrowException(new \RuntimeException('secret-response-detail'));
		$this->mock->append(new Response(401, [], $body));
		$p = new XOAuth2Provider($this->publisher);
		$this->expectException(CommunicationPublishException::class);
		$this->expectExceptionMessageMatches('/^publishing_x_identity_http_401$/D');
		$p->verifyIdentity('example', 'access-secret');
	}

	public function testIdentityHttpFailureRejectsPublication(): void {
		$this->mock->append(new Response(402, [], '{"detail":"secret-provider-detail"}'));
		$result = $this->publisher->publish($this->request(), $this->credentials);
		self::assertSame(ICommunicationPublishResult::REJECTED, $result->getStatus());
		self::assertSame('publishing_x_identity_http_402', $result->getDiagnosticCode());
		self::assertCount(1, $this->history);
	}
}
