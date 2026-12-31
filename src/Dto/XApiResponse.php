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

/** Transport result; callers must verify HTTP status and operation-specific data. */
final class XApiResponse {
	/**
	 * @param int|null $status Known HTTP status, or null if none was obtained.
	 * @param array|null $payload Decoded provider response, never logged or serialized.
	 * @param string|null $failureCode Sanitized phase and transport errno or source location;
	 * null when request and response processing completed without an exception.
	 */
	public function __construct(public readonly ?int $status, private readonly ?array $payload, public readonly ?string $failureCode = null) {}
	public function data(): array { return is_array($this->payload['data'] ?? null) ? $this->payload['data'] : []; }
	public function confirmed(int $status): bool {
		return $this->status === $status && $this->payload !== null && empty($this->payload['errors']);
	}
	public function rejected(): bool { return in_array($this->status, [400, 401, 402, 403, 404, 405, 413, 415, 422, 429], true); }
	/** @return array Token endpoint's top-level response. Never send to an HTTP caller or log. */
	public function tokenPayload(): array { return $this->payload ?? []; }
	public function __debugInfo(): array { return ['status' => $this->status, 'failureCode' => $this->failureCode]; }
	public function __serialize(): array { throw new \LogicException('API responses are not serializable.'); }
}
