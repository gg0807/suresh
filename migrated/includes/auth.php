<?php

declare(strict_types=1);

/**
 * Authentication & Multi-Tenant Session Helpers (PHP 8.3, PDO)
 *
 * PHP 8 changes: mysql_num_rows()/mysql_fetch_assoc() -> db_fetch_assoc(); string-built SQL ->
 * bound parameters; unsalted md5() comparison -> password_verify() against the bcrypt hashes
 * stored in the medcare_php8_XX databases; session id regenerated on login.
 *
 * PHP 8.3 / strict_types pass: scalar return types added; the session getters keep their
 * legacy return values (0 / '' when not logged in). authenticate_user() takes mixed because
 * callers (public/index.php) pass raw $_POST values from non-strict files; anything that is
 * not a string (missing field, array injection like password[]=x) is rejected up front
 * instead of raising a TypeError or an "Array to string conversion" warning.
 *
 * users is not a tenant-scoped table (CLAUDE.md rule 1): username is globally unique
 * (uq_username), and the user's tenant_id is taken from that row into the session.
 *
 * Password hashing (security pass): verification goes only through password_verify(), which
 * reads the algorithm and cost from the stored hash itself (bcrypt $2y$12$ in the seed data;
 * argon2i/argon2id are also accepted when this PHP build supports them, see password_algos()).
 * There is no md5() path. A stored value that password_hash() did not produce (e.g. a legacy
 * 32-hex MD5 string, or argon2 on a build without argon2) is refused, never compared.
 * Unknown usernames are checked against a dummy hash of the same cost, so the response time
 * does not reveal which usernames exist.
 * Stored hashes are never rewritten here, so the users table is left exactly as seeded. There is
 * deliberately no password_needs_rehash() write-back: on PHP 8.3 PASSWORD_DEFAULT is bcrypt
 * cost 10 (8.4 raised it to 12), so on 8.3 it would *downgrade* the existing cost-12 hashes.
 * Moving to a stronger algorithm or cost is a separate change with explicit options.
 *
 * JWT protection (config/jwt.php): a successful authenticate_user() also issues a signed token (lifetime
 * JWT_EXP seconds) in an HttpOnly cookie. The token, not the PHP session, decides whether a request is
 * logged in: require_login() / auth_check() accept the request only with a valid token, and the session is
 * kept in step with the token's user_id + tenant_id (CLAUDE.md rule 1: current_tenant_id() can never
 * disagree with the signed tenant). While the token is valid the user is not asked to log in again, even
 * if the PHP session was lost; once it expires (or is tampered with) the session is cleared and the user
 * is sent back to the login form. Only public/index.php (login form) is reachable without a token.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/jwt.php';

/** Session keys written at login; cleared together when the token is no longer valid. */
const AUTH_SESSION_KEYS = ['user_id', 'tenant_id', 'username', 'full_name', 'role'];

function authenticate_user(mixed $username, mixed $password): bool
{
    // Not a credential: a syntactically valid bcrypt hash with the same cost (12) as the stored
    // hashes, used only so a miss costs the same password_verify() time as a hit.
    $timingDummyHash = '$2y$12$Q3vZ8mWc1RkT7pYb4nHs2eLx9Fq0Gd5Ju6Ka1Mb7Nc3Pd8Re2Sf4T';

    if (!is_string($username) || !is_string($password)) {
        return false;
    }

    $res = db_query(
        'SELECT id, tenant_id, username, full_name, role, email, password_hash '
        . 'FROM users WHERE username = :username AND is_active = 1 LIMIT 1',
        ['username' => $username]
    );
    $user = db_fetch_assoc($res);

    $storedHash = $user === false ? '' : (string) $user['password_hash'];

    // Only hashes produced by password_hash() are accepted (algo is null for MD5 hex or junk).
    $isPasswordHash = $storedHash !== '' && password_get_info($storedHash)['algo'] !== null;

    if ($user !== false && !$isPasswordHash) {
        // Rule 2: id only. No username, no hash value in the log.
        error_log(sprintf('[AUTH] user id %d has no password_hash() hash; login refused', (int) $user['id']));
    }

    // Always run exactly one password_verify() so every failure path takes the same time.
    $verified = password_verify($password, $isPasswordHash ? $storedHash : $timingDummyHash);

    if ($user === false || !$isPasswordHash || !$verified) {
        return false;
    }

    // Sign the token first: if JWT is misconfigured this ends the request before the session is touched.
    $jwt = jwt_issue((int) $user['id'], (int) $user['tenant_id'], (string) $user['role']);

    // Prevent session fixation.
    session_regenerate_id(true);
    auth_fill_session($user);
    jwt_send_cookie($jwt['token'], $jwt['expires_at']);

    db_query('UPDATE users SET last_login = NOW() WHERE id = :id', ['id' => (int) $user['id']]);
    return true;
}

/**
 * true when the request carries a valid JWT. Keeps the session in step with the token:
 *  - no / invalid / expired token -> login data removed from the session (and the stale cookie deleted)
 *  - valid token, session for the same user + tenant -> nothing to do
 *  - valid token, session empty or for someone else -> session rebuilt from the users row, which must still
 *    exist, belong to the token's tenant and be active (a deactivated user cannot ride a token into a new session)
 */
function auth_check(): bool
{
    $token  = jwt_from_request();
    $claims = $token === null ? null : jwt_verify($token);

    if ($claims === null) {
        auth_clear();
        return false;
    }

    if ((int) ($_SESSION['user_id'] ?? 0) === $claims['user_id']
        && (int) ($_SESSION['tenant_id'] ?? 0) === $claims['tenant_id']) {
        return true;
    }

    $user = db_fetch_assoc(db_query(
        'SELECT id, tenant_id, username, full_name, role '
        . 'FROM users WHERE id = :id AND tenant_id = :tenant_id AND is_active = 1 LIMIT 1',
        ['id' => $claims['user_id'], 'tenant_id' => $claims['tenant_id']]
    ));

    if ($user === false) {
        error_log(sprintf('[AUTH] valid token for user id %d, but the user is missing or inactive', $claims['user_id']));
        auth_clear();
        return false;
    }

    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    auth_fill_session($user);

    return true;
}

/**
 * Guard for every page except the public/index.php login form.
 * Browser requests are redirected to the login form; API requests that sent a Bearer token get 401.
 */
function require_login(): void
{
    if (auth_check()) {
        return;
    }

    if (jwt_bearer_header() !== null) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer error="invalid_token"');
        exit('Unauthorized');
    }

    header('Location: index.php');
    exit;
}

/** Ends the login: deletes the token cookie and destroys the session. */
function logout_user(): void
{
    jwt_clear_cookie();
    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/** @param array<string, mixed> $user Row from the users table. */
function auth_fill_session(array $user): void
{
    $_SESSION['user_id']   = $user['id'];
    $_SESSION['tenant_id'] = $user['tenant_id'];
    $_SESSION['username']  = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role']      = $user['role'];
}

/** Removes the login from this session and deletes a stale token cookie, if the browser sent one. */
function auth_clear(): void
{
    if (isset($_COOKIE[JwtConfig::COOKIE_NAME])) {
        jwt_clear_cookie();
    }

    $hadLogin = false;
    foreach (AUTH_SESSION_KEYS as $key) {
        $hadLogin = $hadLogin || isset($_SESSION[$key]);
        unset($_SESSION[$key]);
    }

    if ($hadLogin && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

function current_tenant_id(): int
{
    return isset($_SESSION['tenant_id']) ? (int) $_SESSION['tenant_id'] : 0;
}

function current_user_id(): int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
}

function current_user_role(): string
{
    return isset($_SESSION['role']) ? (string) $_SESSION['role'] : '';
}
