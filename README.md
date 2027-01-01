# XCommunication

BASE3 CommunicationFoundation provider for X API v2. The class map discovers
`xpublisher` as an `ICommunicationPublisher` for platform `x` and account
tag `x_publish`. No global default publisher, publication database, or
account store is provided here. KeyHarbor owns outbound OAuth2 grants; the project owns resource access.
`XCommunicationPlugin::init()` registers `XApiClient` and `XPublisher` as
shared, non-overwriting service factories. Classmap discovery of
`XOAuth2Provider` thus injects the registered publisher and real HTTP
client, instead of recursively auto-mocking an unregistered dependency.

## API behavior

XOAuth2Provider supplies the endpoints and scopes to KeyHarbor. Scope: tweet.read, tweet.write,
users.read, media, offline.access. X renamed the media scope from the
deprecated media.write alias to media. New grants request the canonical
name and KeyHarbor retains its scope validation. The provider verifies the actual
account using GET /2/users/me with user.fields=id,username and the stable
user ID; history uses string IDs. Connection is rejected unless the
returned handle matches the configured X account (case-insensitive).

Identity diagnostics are exposed through the existing OAuth2 result:

| Code | Meaning |
| --- | --- |
| `publishing_x_identity_http_401` | X rejected the token. |
| `publishing_x_identity_http_402` | X requires payment; check API credits and billing. |
| `publishing_x_identity_http_403` | X denied access to the identity endpoint. |
| `publishing_x_identity_http_429` | X limited the request rate. |
| `publishing_x_identity_http_<status>` | Other non-200 HTTP response from X. |
| `publishing_x_identity_request_curl_<errno>` | Guzzle transport failed with the given cURL error number. |
| `publishing_x_identity_<phase>_<type>_<file>_<line>` | Exception during request, body read or decoding; includes short exception class, source filename and line, not exception text. |
| `publishing_x_identity_transport_failed` | No usable HTTP response or additional diagnostic. |
| `publishing_x_identity_response_invalid` | Invalid JSON or error payload despite HTTP 200. |
| `publishing_x_identity_id_invalid` | Missing or invalid string user ID. |
| `publishing_x_identity_username_invalid` | Missing or invalid X username. |
| `publishing_x_identity_handle_mismatch` | Authorized X user differs from configured account. |

No raw response, credentials, full filesystem paths or provider exception text is exposed.
A known non-success HTTP status remains available even if reading its body fails.
No grant is saved on failed verification. Start a new authorization
attempt after correcting the cause; an already consumed code cannot be reused.

JPEG/PNG, one to four images, up to 5 MiB each, optional alternative text.
Title and caption are combined with optional explicit links, mentions and
hashtags. No link is generated automatically. Per-image titles, explicit
post language, arbitrary metadata, video and other unsupported content
are rejected rather than dropped. Text uses a conservative weighted Unicode
precheck of 280 characters; X itself is authoritative for emoji sequences,
URL parsing and normalization. No text is truncated. Upload and metadata
are confirmed before one create call; the API does not retry publication.
A failed upload cannot create a post. Uncertain create outcomes remain
unknown in the existing PublishingRuntime ledger. Reads and deletes verify
the actual remote author before accepting or deleting the recorded post.

API documentation:
- https://docs.x.com/fundamentals/authentication/oauth-2-0/authorization-code
- https://docs.x.com/fundamentals/authentication/oauth-2-0/user-access-token
- https://docs.x.com/x-api/media/upload-media
- https://docs.x.com/x-api/media/create-media-metadata
- https://docs.x.com/x-api/posts/create-post
- https://docs.x.com/x-api/posts/delete-post
- https://docs.x.com/fundamentals/counting-characters

## Tests

Use the existing project Composer autoload and CoreFoundation/Core modules:
`BASE3_TEST_CORE` can be set explicitly when Core is not a sibling of CoreFoundation.

```sh
BASE3_TEST_COMPOSER_AUTOLOAD="$PWD/vendor/autoload.php" \
BASE3_TEST_COREFOUNDATION="$PWD/plugin/CoreFoundation" \
vendor/bin/phpunit --bootstrap plugin/XCommunication/test/bootstrap.php plugin/XCommunication/test
```

Tests use mocked HTTP responses, no live publication, secrets or database.
The plugin wiring test exercises actual Core classmap discovery with isolated
cache files and verifies that the OAuth provider uses the registered HTTP client.

The provider declares 1000 Unicode code points per image alt text, 280
code-point upper bounds for individual title/caption fields, and a combined
280 weighted-character budget. The provider continues to validate the
assembled post using its conservative weighted count. Separate language and
media-title fields are unsupported.

Appended hashtags are separated from preceding post text by one blank line.
The full composed text, including both newlines, is checked against the
platform limit. A hashtag-only post has no leading blank line.
