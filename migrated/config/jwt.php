<?php

declare(strict_types=1);

/**
 * MedCare CRM - JWT login tokens (PHP 8.3, firebase/php-jwt).
 *
 * Settings (migrated/.env or real environment variables, which always win):
 *     JWT_SECRET   HS256 signing key, at least 32 bytes   required (generate one: composer jwt:secret)
 *     JWT_EXP      token lifetime in seconds              default 300, allowed 60 - 86400
 *
 * Flow
 *  - includes/auth.php authenticate_user(): after password_verify() succeeds, jwt_issue() signs a token and
 *    jwt_send_cookie() stores it in an HttpOnly cookie that expires together with the token.
 *  - includes/auth.php require_login() (every page except the public/index.php login form): jwt_from_request()
 *    + jwt_verify(). Valid token -> the page runs, no new login. Missing / expired / tampered token -> the
 *    session is cleared and the user is sent to the login form.
 *  - Logout deletes the cookie (jwt_clear_cookie()).
 *
 * Security rules
 *  - FAIL CLOSED: if firebase/php-jwt is not installed or JWT_SECRET / JWT_EXP is invalid, nobody is
 *    authenticated (HTTP 500 "Configuration error" on the web). Unlike Redis, auth never degrades to "allow".
 *  - The algorithm is pinned to HS256 on decode (Key object), so "alg":"none" and algorithm-confusion tokens
 *    are rejected. iss / aud must match; sub and tid must be positive integers.
 *  - Claims carry ids and role only. No username, name, email or patient data: a JWT payload is only base64,
 *    anyone holding the token can read it (CLAUDE.md rule 2).
 *  - The token and the secret are never logged; only the rejection reason (library message, no token data).
 *  - Stateless: a copied token stays valid until exp even after logout. Keep JWT_EXP short.
 */

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

require_once __DIR__ . '/config.php';

// firebase/php-jwt is installed by Composer; the legacy entry points do not load the autoloader themselves.
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

final readonly class JwtConfig
{
    public const string ALGORITHM        = 'HS256';
    public const string ISSUER           = 'medcare-crm';
    public const string AUDIENCE         = 'medcare-crm-web';
    public const string COOKIE_NAME      = 'medcare_jwt';
    public const int    DEFAULT_TTL      = 300;
    public const int    MIN_TTL          = 60;
    public const int    MAX_TTL          = 86400;
    public const int    MIN_SECRET_BYTES = 32;   // RFC 7518 3.2: HS256 key >= 256 bits
    public const int    MAX_TOKEN_BYTES  = 4096;

    public function __construct(
        #[\SensitiveParameter] public string $secret,
        public int $ttl,
    ) {
        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'JWT_SECRET is missing or shorter than %d bytes (HS256).',
                self::MIN_SECRET_BYTES
            ));
        }
        if ($ttl < self::MIN_TTL || $ttl > self::MAX_TTL) {
            throw new InvalidArgumentException(sprintf(
                'JWT_EXP must be between %d and %d seconds.',
                self::MIN_TTL,
                self::MAX_TTL
            ));
        }
    }

    /**
     * @throws InvalidArgumentException When JWT_SECRET / JWT_EXP is missing or invalid.
     */
    public static function fromEnvironment(): self
    {
        $ttl = filter_var(medcare_env('JWT_EXP', (string) self::DEFAULT_TTL), FILTER_VALIDATE_INT);
        if ($ttl === false) {
            throw new InvalidArgumentException('JWT_EXP must be a whole number of seconds.');
        }

        return new self(medcare_env('JWT_SECRET'), $ttl);
    }

    /**
     * Keeps the secret out of var_dump() / print_r() output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['secret' => '[redacted]', 'ttl' => $this->ttl];
    }
}

/**
 * Ends the request when tokens cannot be issued or checked safely. The reason names the setting / package
 * only, never a value.
 */
function jwt_fail_closed(string $reason): never
{
    error_log('[JWT] ' . $reason);

    if (PHP_SAPI === 'cli') {
        throw new RuntimeException($reason);
    }

    http_response_code(500);
    exit('Configuration error. See the server log.');
}

/**
 * JWT settings, parsed once per request / process (same pattern as app_config()).
 */
function jwt_config(): JwtConfig
{
    static $config = null;

    if ($config instanceof JwtConfig) {
        return $config;
    }

    if (!class_exists(JWT::class)) {
        jwt_fail_closed('firebase/php-jwt is not installed; run "composer install".');
    }

    try {
        $config = JwtConfig::fromEnvironment();
    } catch (InvalidArgumentException $e) {
        jwt_fail_closed($e->getMessage());
    }

    return $config;
}

/**
 * Signs a token for a user who has just passed password_verify().
 *
 * @return array{token: string, expires_at: int}
 */
function jwt_issue(int $userId, int $tenantId, string $role): array
{
    $config = jwt_config();
    $now    = time();
    $exp    = $now + $config->ttl;

    $payload = [
        'iss'  => JwtConfig::ISSUER,
        'aud'  => JwtConfig::AUDIENCE,
        'sub'  => (string) $userId,
        'tid'  => $tenantId,
        'role' => $role,
        'iat'  => $now,
        'nbf'  => $now,
        'exp'  => $exp,
        'jti'  => bin2hex(random_bytes(16)),
    ];

    return [
        'token'      => JWT::encode($payload, $config->secret, JwtConfig::ALGORITHM),
        'expires_at' => $exp,
    ];
}

/**
 * Verifies signature, algorithm, nbf / exp, issuer and audience.
 *
 * @return array{user_id: int, tenant_id: int, role: string, expires_at: int}|null null = not authenticated.
 */
function jwt_verify(string $token): ?array
{
    if ($token === '' || strlen($token) > JwtConfig::MAX_TOKEN_BYTES) {
        return null;
    }

    $config = jwt_config();

    try {
        $claims = (array) JWT::decode($token, new Key($config->secret, JwtConfig::ALGORITHM));
    } catch (ExpiredException) {
        return null; // normal end of a login, not worth a log line
    } catch (UnexpectedValueException | LogicException $e) {
        // Bad signature, wrong alg, malformed token, nbf in the future. The message never contains the token.
        error_log('[JWT] token rejected: ' . $e->getMessage());

        return null;
    }

    if (($claims['iss'] ?? null) !== JwtConfig::ISSUER || ($claims['aud'] ?? null) !== JwtConfig::AUDIENCE) {
        error_log('[JWT] token rejected: wrong issuer or audience');

        return null;
    }

    $positiveInt = ['options' => ['min_range' => 1]];
    $userId      = filter_var($claims['sub'] ?? null, FILTER_VALIDATE_INT, $positiveInt);
    $tenantId    = filter_var($claims['tid'] ?? null, FILTER_VALIDATE_INT, $positiveInt);
    $role        = $claims['role'] ?? null;
    $exp         = $claims['exp'] ?? null;

    if ($userId === false || $tenantId === false || !is_string($role) || $role === '' || !is_int($exp)) {
        error_log('[JWT] token rejected: missing or invalid claims');

        return null;
    }

    return [
        'user_id'    => $userId,
        'tenant_id'  => $tenantId,
        'role'       => $role,
        'expires_at' => $exp,
    ];
}

/**
 * The token sent with this request: "Authorization: Bearer <token>" (API clients) first, then the cookie.
 */
function jwt_from_request(): ?string
{
    $header = jwt_bearer_header();
    if ($header !== null) {
        return $header;
    }

    $cookie = $_COOKIE[JwtConfig::COOKIE_NAME] ?? null;

    return is_string($cookie) && $cookie !== '' ? $cookie : null;
}

/** The Bearer token from the Authorization header, or null when the request has none. */
function jwt_bearer_header(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;

    if (is_string($header) && preg_match('/^Bearer\s+(\S+)$/iD', trim($header), $m) === 1) {
        return $m[1];
    }

    return null;
}

/**
 * Stores the token in an HttpOnly cookie (not readable by JavaScript) that expires with the token.
 * SameSite=Lax: sent on normal navigation, not on cross-site form posts.
 */
function jwt_send_cookie(#[\SensitiveParameter] string $token, int $expiresAt): void
{
    if (headers_sent()) {
        error_log('[JWT] headers already sent; login cookie not set');

        return;
    }

    setcookie(JwtConfig::COOKIE_NAME, $token, [
        'expires'  => $expiresAt,
        'path'     => '/',
        'secure'   => jwt_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[JwtConfig::COOKIE_NAME] = $token; // visible to the rest of this request
}

function jwt_clear_cookie(): void
{
    unset($_COOKIE[JwtConfig::COOKIE_NAME]);

    if (headers_sent()) {
        return;
    }

    setcookie(JwtConfig::COOKIE_NAME, '', [
        'expires'  => 1,
        'path'     => '/',
        'secure'   => jwt_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * true for HTTPS requests, so the cookie gets the Secure flag. Plain HTTP (php -S on 127.0.0.1, the local
 * Docker stack on :8083) gets a non-Secure cookie, otherwise the browser would drop it and login would loop.
 * X-Forwarded-Proto is not trusted here: it can be sent by any client.
 */
function jwt_request_is_https(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';

    return (is_string($https) && $https !== '' && strtolower($https) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}
