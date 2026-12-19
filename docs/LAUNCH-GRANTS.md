# Central launch grants

Central Connect can exchange a short-lived, single-use Central launch grant for a WordPress administrator session without calling Central. Signed mode is enabled per WordPress installation by defining `CENTRAL_LAUNCH_CONFIG` in `wp-config.php`:

```php
define( 'CENTRAL_LAUNCH_CONFIG', '/etc/central-connect/site-launch.json' );
```

The constant names a local JSON file. Provision this file from trusted deployment configuration, outside the web root and writable only by the provisioning identity:

```json
{
  "issuer": "https://issuer.example",
  "audience": "https://example.org/wordpress",
  "environment_id": "environment-42",
  "account_id": "12345",
  "keys": {
    "launch-key-1": "-----BEGIN PUBLIC KEY-----\n<base64-encoded RSA public key>\n-----END PUBLIC KEY-----\n"
  },
  "replay_dir": "/var/lib/central-connect/site-launch-replays",
  "wp_user_id": 12
}
```

- Match the signer's `iss`, `aud`, `environment_id`, and `sub` exactly as strings. `audience` is the canonical HTTPS WordPress installation URL (`siteurl`, not necessarily `home`), including any installation path, with no trailing slash, credentials, query, or fragment. Do not populate bindings from browser parameters or request host headers.
- `keys` maps each allowed `kid` to a PEM RSA public key of at least 2048 bits. PHP's OpenSSL extension is required; no Composer package or network key discovery is used.
- `wp_user_id` is a positive JSON integer identifying an existing local user with `manage_options`. On multisite, the user must also be a member of the target site.
- `replay_dir` is a dedicated, pre-created, absolute persistent directory outside all web roots. Give only the redeeming runtimes access (e.g. `0700` for one service identity or a protected group with suitable write permissions and file inheritance). All workers and consumers for the site must use the same directory on a filesystem that provides cross-worker `flock()` and atomic `mkdir()`. Do not replace/delete the directory or its lock file while consumers are running. The verifier retains markers through the grant's acceptance window plus two minutes, prunes expired markers on redemption, and fails closed if storage is unavailable or 4,096 markers are still live. Keep the signer and consumers time-synchronized.

## Wire contract

Send a compact JWS using unpadded base64url and an RS256 signature. Its protected header contains `typ: "central-launch+jwt"`, `alg: "RS256"`, and the configured `kid`. The payload contains exactly `iss`, `aud`, `sub`, `environment_id`, `scope`, `jti`, `iat`, and `exp`. Use a fresh `jti` consisting of the unpadded base64url encoding of 32 random bytes. Set `iat` and `exp` to integer Unix seconds and `exp = iat + 60`. The verifier allows five seconds of clock skew. Scope is one of `wp-admin`, `files`, `database`, or `goaccess`.

WordPress accepts only `wp-admin`, submitted as the `central_launch_grant` form field in an HTTPS POST to `<audience>/wp-login.php`. It ignores request-supplied user IDs and redirect URLs. By default it sends the browser to the configured installation's `/wp-admin/`. For administrators who can manage plugins, `destination=w3tc-setup` opens the W3 Total Cache setup guide if the plugin is active, Installed Plugins if it is inactive, or Add Plugins if it is missing and the administrator can install it. `destination=w3tc-manage` opens Installed Plugins filtered to W3 Total Cache. Installation, activation and removal use native WordPress controls and permissions, without a Central REST token exchange. The WordPress cookie is non-remembered and the session is limited to 30 minutes. Behind a TLS terminator, configure WordPress to recognize HTTPS through the trusted proxy.

Central can manage W3 Total Cache inline using HTTPS POST to the installation's
`bgc/v1/optimize` REST route with a JSON `{ "action": "...", "grant": "..." }`
body. `status`, `enable`, and `remove` require distinct `w3tc-status`,
`w3tc-enable`, and `w3tc-remove` grants, respectively. The route returns only
installation/activation state and never issues a cookie or a general REST
token. The site administrator must have the corresponding WordPress plugin
capabilities. The plugin file and official package are fixed on the server;
plugin changes on multisite or sites needing filesystem credentials must be
made in WordPress Admin.

Cloud Apps can load `src/Authentication/LaunchGrant.php` from a trusted absolute filesystem path without loading WordPress. Call `Central\Connect\Authentication\LaunchGrant::redeem($grant, $config, $scope)` with the trusted JSON configuration as an associative array and the handler's fixed scope. `true` means the grant was verified and consumed; do not retry that grant to create another session.

## Rollout

Deploy compatible consumers, provision the site config and shared replay storage, and coordinate signer and browser POST cutover before enabling the constant. Defining it disables remote site-token and environment-token validation, including the REST `/bgc/v1/auth` exchange, even if the configuration is unreadable or malformed. Standard WordPress password login and already-issued local REST access tokens are unaffected. A launch grant cannot authenticate against REST or be used to mint a REST access token.

To rotate keys, distribute the new `kid` and public key to every consumer before the signer uses it. Keep the old public key available until its grants expire, unless it must be revoked immediately. Do not re-enable the legacy browser exchange as a fallback for config or key errors.
