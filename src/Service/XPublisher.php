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

namespace Base3\XCommunication\Service;

use Base3\CommunicationFoundation\Api\ICommunicationPost;
use Base3\CommunicationFoundation\Api\ICommunicationPublishRequest;
use Base3\CommunicationFoundation\Api\ICommunicationPublishResult;
use Base3\CommunicationFoundation\Api\IPublishingCredentials;
use Base3\CommunicationFoundation\Base\AbstractCommunicationPublisher;
use Base3\CommunicationFoundation\Dto\PublishingCapabilities;
use Base3\CommunicationFoundation\Dto\PublishingTarget;
use Base3\CommunicationFoundation\Exception\CommunicationPublishException;
use Base3\CommunicationFoundation\Exception\CommunicationValidationException;
use Base3\CommunicationFoundation\Model\CommunicationPublishResult;
use Base3\XCommunication\Dto\XApiResponse;
use Base3\XCommunication\Dto\XOAuthCredentials;

/** X API v2 image posts, using the existing provider-neutral publishing contract. */
final class XPublisher extends AbstractCommunicationPublisher {
	private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
	private const MAX_POST_TEXT_LENGTH = 280;
	private const MAX_ALT_TEXT_LENGTH = 1000;

	public function __construct(private readonly XApiClient $api) {}
	public static function getName(): string { return 'xpublisher'; }
	public function getPlatform(): string { return 'x'; }
	public function getAccountTag(): string { return 'x_publish'; }
	public function getCapabilities(): PublishingCapabilities {
		return new PublishingCapabilities(['image'], 1, 4, true, true, true,
			textLimits: ['title' => self::MAX_POST_TEXT_LENGTH, 'caption' => self::MAX_POST_TEXT_LENGTH, 'alt_text' => self::MAX_ALT_TEXT_LENGTH],
			combinedWeightedTextLimit: self::MAX_POST_TEXT_LENGTH, mediaTitle: false, language: false);
	}

	public function validate(ICommunicationPost $post): void {
		parent::validate($post);
		$this->text($post);
		$this->files($post);
	}

	public function resolveTarget(IPublishingCredentials $credentials): PublishingTarget {
		$c = $this->credentials($credentials);
		$target = $this->identity($c->handle, $c->token());
		if ($target->externalId !== $c->userId) throw new CommunicationPublishException('publishing_x_target_changed');
		return $target;
	}

	/** Verify the token's actual account at OAuth connection, before any token is stored. */
	public function verifyConnection(string $handle, #[\SensitiveParameter] string $token): PublishingTarget {
		return $this->identity($handle, $token);
	}

	private function identity(string $handle, #[\SensitiveParameter] string $token): PublishingTarget {
		$response = $this->api->currentUser($token);
		// A known non-success status is definitive even if reading its body failed.
		if ($response->status !== null && $response->status !== 200) {
			throw new CommunicationPublishException('publishing_x_identity_http_' . $response->status);
		}
		if ($response->failureCode !== null) {
			throw new CommunicationPublishException('publishing_x_identity_' . $response->failureCode);
		}
		if ($response->status === null) {
			throw new CommunicationPublishException('publishing_x_identity_transport_failed');
		}
		if (!$response->confirmed(200)) {
			throw new CommunicationPublishException('publishing_x_identity_response_invalid');
		}
		$data = $response->data();
		if (!$this->validId($data['id'] ?? null)) {
			throw new CommunicationPublishException('publishing_x_identity_id_invalid');
		}
		if (!is_string($data['username'] ?? null) || !preg_match('/^[A-Za-z0-9_]{1,15}$/D', $data['username'])) {
			throw new CommunicationPublishException('publishing_x_identity_username_invalid');
		}
		if (strcasecmp($data['username'], $handle) !== 0) {
			throw new CommunicationPublishException('publishing_x_identity_handle_mismatch');
		}
		return new PublishingTarget('x', $data['id'], $data['username']);
	}

	public function publish(ICommunicationPublishRequest $request, IPublishingCredentials $credentials): ICommunicationPublishResult {
		$c = $this->credentials($credentials);
		$target = $request->getTarget();
		$this->assertTarget($target);
		$post = $request->getPost();
		$this->validate($post);
		try {
			$current = $this->resolveTarget($c);
		} catch (CommunicationPublishException $e) {
			return $this->rejected($e->getMessage());
		}
		if ($current->externalId !== $target->externalId) return $this->rejected('publishing_x_target_changed');
		$ids = [];
		// Upload failures cannot have created a post. Never retry an upload or create call internally.
		foreach ($post->getMedia() as $item) {
			$bytes = @file_get_contents($item->getSource(), false, null, 0, self::MAX_IMAGE_BYTES + 1);
			if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) return $this->rejected('publishing_x_media_invalid');
			$r = $this->api->request('POST', '/media/upload', $c, ['json' => ['media' => base64_encode($bytes), 'media_category' => 'tweet_image']]);
			unset($bytes);
			$data = $r->data();
			if (!$r->confirmed(200) || !$this->validId($data['id'] ?? null)
				|| (isset($data['processing_info']) && ($data['processing_info']['state'] ?? null) !== 'succeeded')) {
				return $this->rejected('publishing_x_media_upload_failed', null, $r->status);
			}
			$id = $data['id'];
			if ($item->getAltText() !== null) {
				$r = $this->api->request('POST', '/media/metadata', $c, ['json' => [
					'id' => $id, 'metadata' => ['alt_text' => ['text' => $item->getAltText()]]
				]]);
				if (!$r->confirmed(200) || ($r->data()['id'] ?? null) !== $id) {
					return $this->rejected('publishing_x_media_metadata_failed', null, $r->status);
				}
			}
			$ids[] = $id;
		}
		$r = $this->api->request('POST', '/tweets', $c, ['json' => ['text' => $this->text($post), 'media' => ['media_ids' => $ids]]]);
		$id = $r->data()['id'] ?? null;
		if ($r->confirmed(201) && $this->validId($id)) {
			return new CommunicationPublishResult(ICommunicationPublishResult::SUCCEEDED, $id, $this->url($current, $id), null, 201);
		}
		return $this->failure($r, 'publishing_x_create');
	}

	public function getPost(PublishingTarget $target, string $externalId, IPublishingCredentials $credentials): ICommunicationPublishResult {
		$this->assertTarget($target, $externalId);
		$c = $this->credentials($credentials);
		try {
			$current = $this->resolveTarget($c);
		} catch (CommunicationPublishException $e) {
			return $this->rejected($e->getMessage(), $externalId);
		}
		if ($current->externalId !== $target->externalId) return $this->rejected('publishing_x_target_changed', $externalId);
		$r = $this->api->request('GET', '/tweets/' . $externalId, $c, ['query' => ['tweet.fields' => 'author_id']]);
		$data = $r->data();
		if ($r->confirmed(200) && ($data['id'] ?? null) === $externalId && ($data['author_id'] ?? null) === $target->externalId) {
			return new CommunicationPublishResult(ICommunicationPublishResult::SUCCEEDED, $externalId, $this->url($current, $externalId), null, 200);
		}
		return $this->failure($r, 'publishing_x_read', $externalId);
	}

	public function deletePost(PublishingTarget $target, string $externalId, IPublishingCredentials $credentials): ICommunicationPublishResult {
		if ($this->getPost($target, $externalId, $credentials)->getStatus() !== ICommunicationPublishResult::SUCCEEDED) {
			return $this->rejected('publishing_x_delete_precondition_failed', $externalId);
		}
		$r = $this->api->request('DELETE', '/tweets/' . $externalId, $this->credentials($credentials));
		if ($r->confirmed(200) && ($r->data()['deleted'] ?? null) === true) {
			return new CommunicationPublishResult(ICommunicationPublishResult::SUCCEEDED, $externalId, null, null, 200);
		}
		return $this->failure($r, 'publishing_x_delete', $externalId);
	}

	private function credentials(IPublishingCredentials $credentials): XOAuthCredentials {
		if (!$credentials instanceof XOAuthCredentials) throw new CommunicationValidationException('publishing_x_invalid_credentials');
		return $credentials;
	}
	private function validId(mixed $id): bool { return is_string($id) && preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1; }
	private function assertTarget(PublishingTarget $target, ?string $postId = null): void {
		if ($target->platform !== 'x' || !$this->validId($target->externalId) || ($postId !== null && !$this->validId($postId))) {
			throw new CommunicationValidationException('publishing_x_invalid_target');
		}
	}
	private function url(PublishingTarget $target, string $id): string { return 'https://x.com/' . $target->handle . '/status/' . $id; }
	private function rejected(string $code, ?string $id = null, ?int $http = null): ICommunicationPublishResult {
		return new CommunicationPublishResult(ICommunicationPublishResult::REJECTED, $id, null, $code, $http);
	}
	private function failure(XApiResponse $r, string $operation, ?string $id = null): ICommunicationPublishResult {
		return new CommunicationPublishResult($r->rejected() ? ICommunicationPublishResult::REJECTED : ICommunicationPublishResult::UNKNOWN,
			$id, null, $operation . ($r->rejected() ? '_rejected' : '_unknown'), $r->status);
	}

	private function text(ICommunicationPost $post): string {
		$lines = array_values(array_filter([$post->getTitle(), $post->getCaption()], static fn($v) => $v !== null && $v !== ''));
		foreach ($post->getMentions() as $mention) {
			$handle = ltrim($mention->accountIdentifier, '@');
			if (!preg_match('/^[A-Za-z0-9_]{1,15}$/D', $handle)) throw new CommunicationValidationException('publishing_x_invalid_mention');
			$lines[] = ($mention->label === '@' . $handle ? '' : $mention->label . ' ') . '@' . $handle;
		}
		if ($post->getLink() !== null) $lines[] = $post->getLink();
		foreach ($post->getLinks() as $link) $lines[] = $link->label . ' ' . $link->url;
		$tags = [];
		foreach ($post->getTags() as $tag) {
			$tag = ltrim(trim($tag), '#');
			if (!preg_match('/^[\p{L}\p{M}\p{N}_]+$/uD', $tag)) throw new CommunicationValidationException('publishing_x_invalid_hashtag');
			$tags[mb_strtolower($tag, 'UTF-8')] ??= '#' . $tag;
		}
		$text = implode("\n", $lines);
		if ($tags !== []) {
			$text = rtrim($text, "\r\n");
			$text .= ($text === '' ? '' : "\n\n") . implode(' ', $tags);
		}
		if (!mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)
			|| $this->weightedLength($text) > self::MAX_POST_TEXT_LENGTH) throw new CommunicationValidationException('publishing_x_text_too_long_or_invalid');
		return $text;
	}

	/** Conservative Unicode weighted count; multi-codepoint emoji and long URLs may count higher than X. Never truncate. */
	private function weightedLength(string $text): int {
		$weight = 0;
		foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
			$n = mb_ord($char, 'UTF-8');
			$weight += ($n <= 0x10ff || ($n >= 0x2000 && $n <= 0x200d) || ($n >= 0x2010 && $n <= 0x201f)
				|| ($n >= 0x2032 && $n <= 0x2037)) ? 1 : 2;
		}
		// X counts even short URLs as 23 characters. Full-length counting alone is not safe for short URLs.
		preg_match_all('~https?://[^\s]+~iu', $text, $urls);
		foreach ($urls[0] as $url) $weight += max(0, 23 - mb_strlen($url, 'UTF-8'));
		return $weight;
	}

	private function files(ICommunicationPost $post): void {
		foreach ($post->getMedia() as $item) {
			$path = $item->getSource();
			if (str_contains($path, '://') || str_contains($path, "\0") || !is_readable($path) || !is_file($path)) {
				throw new CommunicationValidationException('publishing_x_media_invalid');
			}
			$size = @filesize($path);
			$image = @getimagesize($path);
			if ($size === false || $size <= 0 || $size > self::MAX_IMAGE_BYTES || $image === false
				|| !in_array($image['mime'], ['image/jpeg', 'image/png'], true)
				|| ($item->getMimeType() !== null && $item->getMimeType() !== $image['mime'])) {
				throw new CommunicationValidationException('publishing_x_media_invalid');
			}
		}
	}
}
