# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-10-20

### Added
- `firebase-app-check` middleware verifying the `X-Firebase-AppCheck` token per request: soft
  enforcement for reads and for routes taking `firebase-app-check:soft`, hard enforcement otherwise,
  verdicts cached per project and bounded by the token's own expiry, outages never cached, unknown
  or unconfigured projects rejected whatever the mode.
- Projects keyed by name with aliases; credentials as a key file path, JSON string or array.
- `AppCheck` facade with `verify()`, `project()`, `skipWhen()`, `resolveProjectUsing()`,
  `rejectUsing()` and `reportUsing()`.
- `IdTokenVerifier` and `Identity` for Firebase ID-token sign-in, with `InvalidIdToken` and
  `IdTokenVerificationFailed`.
- `AppCheck::fake()` and `IdTokenVerifier::fake()` with recorded verifications and assertions.
