# Privacy

XCommunication sends the selected images (including embedded metadata),
caption, optional links, tags, mentions and alternative text to X when
the caller explicitly publishes. X is an external recipient; content may
be public, copied or processed outside the operator's jurisdiction. Review
consent, copyright, image metadata and applicable transfer arrangements.

The provider also processes the selected user's X handle, stable account
ID, post IDs and ephemeral OAuth access token over HTTPS. It performs
identity verification before publication and before read/delete operations.
Identity failures expose only diagnostic codes, numeric HTTP status or cURL
error number, and short exception class, source filename and line number
to authorized callers. Exception text, full paths and stack traces are not exposed. The actual username, user ID, token and raw provider
error response are not included in the failure diagnostic.
X uses the canonical media scope, which permits uploading and accessing
media on behalf of the authorized user. This publisher uses it for the
selected publication media, not general media collection.
KeyHarbor, not this provider module, transmits the app client secret and authorization code or refresh token to X's fixed token endpoint. Raw responses, authentication
headers and exception bodies must not be logged. This module has no
persistent token, image or post store. The host owns authentication,
authorization, encrypted token storage, post ledger retention and erasure.
Disconnecting local credentials does not delete external posts. Remote
deletion is separately requested; third-party copies may remain. Verify
actual deployment logging, backup retention and revocation.

Declared text limits introduce no new credentials, storage or external data transfer.

The caption/hashtag paragraph separator changes text formatting only; it
adds no fields, persistence, recipients or external data processing.
