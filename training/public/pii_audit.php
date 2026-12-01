<?php
/**
 * MedCare CRM - Exercise 02 Code Audit (training / dev tool only - do NOT deploy to production)
 *
 * Tick files from classes/, includes/, logs/ and public/ and the page checks:
 *   1. PCI / PII written to disk in plain text (patient identifiers, addresses, card inputs)
 *   2. Authentication trace (require_login(), current_tenant_id()) + auth issues
 *   3. SQL construction (e.g. PatientManager::searchPatients())
 *   4. Data isolation (tenant_id scoping, OR without parentheses)
 *   5. PHP 8.3 syntax / comparison issues
 * Every result has file:line and is saved to reports/<name>_<YYYYMMDD_HHMMSS>.txt.
 * Scanned files are only read, never modified. Evidence is masked (no raw PII / card data).
 * Standalone: no DB, no app includes. Runs on PHP 5.6 and PHP 8.3.
 */

date_default_timezone_set('Asia/Singapore');

$root       = dirname(dirname(__FILE__));
$folders    = array('classes', 'includes', 'logs', 'public');
$report_dir = $root . '/reports';

$categories = array(
    'pii'        => 'PCI / PII written to disk in plain text',
    'auth_trace' => 'Authentication trace',
    'auth_issue' => 'Authentication issues',
    'sql'        => 'SQL construction',
    'isolation'  => 'Data isolation (multi-tenant)',
    'php83'      => 'PHP 8.3 compatibility',
);

// PCI / PII data types: label + redaction rule
$rules = array(
    'card'        => array('PCI - Card number',       'Never log or store the card number; keep card_last4 only. Never store CVV / expiry.'),
    'national_id' => array('PII - National ID',       'Never log national_id; reference the record by patient_id.'),
    'payload'     => array('PII - Full payload',      'Never dump $data / $_POST / $context; log an allow-list of non-sensitive keys.'),
    'address'     => array('PII - Address',           'Drop address from logs.'),
    'dob'         => array('PII - Date of birth',     'Drop dob from logs.'),
    'phone'       => array('PII - Phone',             'Log last 4 digits only (***-0103).'),
    'email'       => array('PII - Email',             'Mask the local part (d***@example.test).'),
    'name'        => array('PII - Patient name',      'Replace names / search terms with patient_id.'),
    'sql'         => array('PII - Raw SQL values',    'Log the SQL template, never the literal values.'),
    'crypto'      => array('PII - Plaintext at rest', 'base64 is not encryption; use openssl_encrypt (AES-256-GCM) with a managed key.'),
);

// PHP code: disk sinks and sensitive fields
$code_sink   = '/\b(log_crm_event|error_log|file_put_contents|fwrite)\s*\(/';
$code_fields = array(
    'card'        => '/card_(number|input)/i',
    'national_id' => '/national_id|nric/i',
    'payload'     => '/\$data\b|\$_POST|\$_REQUEST|payload/i',
    'address'     => '/address/i',
    'dob'         => '/\bdob\b/i',
    'phone'       => '/phone/i',
    'email'       => '/email/i',
    'sql'         => '/\$sql\b/',
);

// Log files: plain-text sensitive values already on disk
$log_patterns = array(
    'card'        => '/"card_(input|number)"\s*:\s*"[^"]+"|\b\d{4}[- ]?(\d{4}|X{4})[- ]?(\d{4}|X{4})[- ]?\d{4}\b|\b\d{13,19}\b/i',
    'national_id' => '/\b[STFGM]\d{7}[A-Z]\b|"national_id"/',
    'payload'     => '/"payload"\s*:/',
    'address'     => '/"address"|#\d{2}-\d{2}/',
    'dob'         => '/"dob"/',
    'phone'       => '/\+?\d{2,3}[- ]\d{4}[- ]\d{4}/',
    'email'       => '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
    'name'        => '/"(first_name|last_name|full_name)"|keyword="[^"]*"/',
    'sql'         => '/SQL:\s*(INSERT|UPDATE|DELETE|SELECT)\b/i',
);

// PHP 8.3 line rules: regex, finding, fix, tag
$php83_rules = array(
    array('/\bmysql_\w+\s*\(/', 'ext/mysql function - removed in PHP 7.0 (fatal: undefined function)', 'Use PDO prepared statements.', ''),
    array('/(?<![\w>:$])each\s*\(/', 'each() - removed in PHP 8.0 (fatal)', 'Use foreach.', ''),
    array('/(?<![\w>:$])eregi?\s*\(/', 'ereg() / eregi() - removed in PHP 7.0 (fatal)', 'Use preg_match() (or filter_var() for email).', ''),
    array('/(?<![\w>:$])split\s*\(/', 'split() - removed in PHP 7.0 (fatal)', 'Use explode() or preg_split().', ''),
    array('/\bcreate_function\s*\(/', 'create_function() - removed in PHP 8.0 (fatal)', 'Use an anonymous function.', ''),
    array('/\bget_magic_quotes_gpc\s*\(/', 'get_magic_quotes_gpc() - removed in PHP 8.0 (fatal)', 'Remove the call; magic quotes no longer exist.', ''),
    array('/\bmcrypt_\w+\s*\(|\bMCRYPT_\w+/', 'mcrypt - removed in PHP 7.2', 'Use openssl_encrypt() (AES-256-GCM).', ''),
    array('/\bimplode\s*\(\s*\$[\w\[\]\'"]+\s*,\s*[\'"]/', 'implode($array, $glue) reversed arguments - removed in PHP 8.0 (TypeError)', 'Use implode($glue, $array).', ''),
    array('/^\s*var\s+\$/', 'PHP 4 "var" property declaration (legacy)', 'Declare with visibility and type, e.g. private int $tenantId.', ''),
    array('/(?<![=!<>])(==|!=)\s*0(?![\w.])/', 'Loose comparison with 0 - PHP 8 changed string-to-number comparison (\'pending\' == 0 was true, now false)', 'Use strict comparison (=== / !==) against the intended value.', 'loose0'),
    array("/'0000-00-00'/", "Zero date '0000-00-00' - rejected by strict sql_mode; php8 schema uses NULL", 'Use NULL for missing dates.', ''),
);

/** Mask sensitive values so neither the page nor the report shows raw data. */
function pa_mask($text) {
    $text = preg_replace('/"(national_id|dob|card_input|card_number|address)"\s*:\s*"[^"]*"/', '"$1":"[REDACTED]"', $text);
    $text = preg_replace('/\b([STFGM])\d{7}([A-Z])\b/', '$1*******$2', $text);
    $text = preg_replace('/\b\d{4}[- ]?(?:\d{4}|X{4})[- ]?(?:\d{4}|X{4})[- ]?(\d{4})\b/i', '****$1', $text);
    $text = preg_replace('/\b\d{9,15}(\d{4})\b/', '****$1', $text);
    $text = preg_replace('/([A-Za-z0-9])[A-Za-z0-9._%+-]*@/', '$1***@', $text);
    $text = preg_replace('/\+?\d{2,3}[- ]\d{4}[- ](\d{4})/', '***-$1', $text);
    $text = preg_replace('/\d+[^",#]*,\s*#\d{2}-\d{2}/', '[ADDRESS]', $text);
    $text = preg_replace('/#\d{2}-\d{2}/', '[ADDRESS]', $text);
    $text = preg_replace('/keyword="[^"]*"/', 'keyword="[REDACTED]"', $text);
    $text = preg_replace('/\s+/', ' ', trim($text));
    return strlen($text) > 220 ? substr($text, 0, 220) . '...' : $text;
}

function pa_h($s) {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** Lines from $i up to the first line containing ';' (max $max lines), joined. */
function pa_statement($lines, $i, $max = 8) {
    $s     = '';
    $count = count($lines);
    for ($j = $i; $j < $count && $j < $i + $max; $j++) {
        $s .= ' ' . trim($lines[$j]);
        if (strpos($lines[$j], ';') !== false) {
            break;
        }
    }
    return $s;
}

/** Function body from its definition line to the closing '}' line (max $max lines), joined. */
function pa_block($lines, $i, $max = 12) {
    $s     = '';
    $count = count($lines);
    for ($j = $i; $j < $count && $j < $i + $max; $j++) {
        $s .= ' ' . trim($lines[$j]);
        if ($j > $i && trim($lines[$j]) === '}') {
            break;
        }
    }
    return $s;
}

function pa_add(&$out, $cat, $file, $line, $ctx, $finding, $evidence, $fix, $tag = '') {
    $out[] = array(
        'cat' => $cat, 'file' => $file, 'line' => $line, 'ctx' => $ctx, 'finding' => $finding,
        'evidence' => pa_mask($evidence), 'fix' => $fix, 'tag' => $tag, 'seq' => count($out),
    );
}

/** Scan a PHP file with all checks. Appends to $out (findings) and $sql_trace (every SQL statement). */
function pa_scan_php($rel, $lines, &$out, &$sql_trace) {
    global $rules, $code_sink, $code_fields, $php83_rules;

    $all  = implode("\n", $lines);
    $has_regen = preg_match('/session_regenerate_id\s*\(/', $all);
    $has_require_login_call = false;

    // Declared properties (for the dynamic-property check)
    $declared = array();
    foreach ($lines as $l) {
        if (preg_match('/^\s*(?:var|public|protected|private)(?:\s+static)?(?:\s+\??[\w\\\\]+)?\s+\$(\w+)/', $l, $m)) {
            $declared[$m[1]] = true;
        }
    }

    $class = '';  $class_depth = -1; $class_in = false;
    $func  = '';  $func_depth  = -1; $func_in  = false;
    $null_params = array();
    $depth = 0;
    $in_comment = false;
    $count = count($lines);

    for ($i = 0; $i < $count; $i++) {
        $line = $lines[$i];
        $n    = $i + 1;
        $t    = ltrim($line);

        // Skip comments
        if ($in_comment) {
            if (strpos($line, '*/') !== false) {
                $in_comment = false;
            }
            continue;
        }
        if (strpos($t, '/*') === 0) {
            if (strpos($line, '*/') === false) {
                $in_comment = true;
            }
            continue;
        }
        if ($t === '' || strpos($t, '//') === 0 || strpos($t, '#') === 0 || strpos($t, '*') === 0) {
            continue;
        }

        // Track class / function context
        if (preg_match('/^\s*(?:abstract\s+|final\s+)?class\s+(\w+)/', $line, $m)) {
            $class = $m[1]; $class_depth = $depth; $class_in = false;
        }
        $is_def = false;
        if (preg_match('/\bfunction\s+(\w+)\s*\(([^)]*)\)?/', $line, $m)) {
            $is_def = true;
            $func = $m[1]; $func_depth = $depth; $func_in = false;
            $null_params = array();
            $seen_optional = false;
            $flagged_order = false;
            foreach (explode(',', isset($m[2]) ? $m[2] : '') as $p) {
                $p = trim($p);
                if ($p === '' || strpos($p, '$') === false) {
                    continue;
                }
                if (preg_match('/\$(\w+)\s*=\s*null\b/i', $p, $pm)) {
                    $null_params[$pm[1]] = true;
                }
                if (strpos($p, '=') !== false) {
                    $seen_optional = true;
                } elseif ($seen_optional && !$flagged_order) {
                    $flagged_order = true;
                    $ctx_tmp = ($class !== '' ? $class . '::' : '') . $func . '()';
                    pa_add($out, 'php83', $rel, $n, $ctx_tmp, 'Optional parameter declared before required parameter ' . $p . ' - deprecated in PHP 8.0', $line, 'Move required parameters first (and update callers).');
                }
            }
        }
        $ctx = $func !== '' ? (($class !== '' ? $class . '::' : '') . $func . '()') : ($class !== '' ? $class : '(top level)');

        // ---- 1. PCI / PII written to disk ----
        if (!$is_def && preg_match($code_sink, $line)) {
            $stmt = pa_statement($lines, $i);
            foreach ($code_fields as $type => $regex) {
                if (preg_match($regex, $stmt)) {
                    pa_add($out, 'pii', $rel, $n, $ctx, $rules[$type][0], $stmt, $rules[$type][1]);
                }
            }
        }
        if (preg_match('/json_encode\(\s*\$(context|data|payload|_POST|_REQUEST)\b/', $line)) {
            for ($j = $i; $j < $count && $j <= $i + 3; $j++) {
                if (preg_match($code_sink, $lines[$j])) {
                    pa_add($out, 'pii', $rel, $n, $ctx, $rules['payload'][0] . ' (unredacted logger writes the whole context to disk at line ' . ($j + 1) . ')', $line, $rules['payload'][1]);
                    break;
                }
            }
        }
        if (preg_match('/base64_encode\(\s*\$(plaintext|note|data)\b/', $line)) {
            pa_add($out, 'pii', $rel, $n, $ctx, $rules['crypto'][0], $line, $rules['crypto'][1]);
        }

        // ---- 2. Authentication trace + issues ----
        if ($is_def && ($func === 'require_login' || $func === 'current_tenant_id')) {
            $body = pa_block($lines, $i);
            preg_match_all('/\$_SESSION\[\s*\'(\w+)\'\s*\]/', $body, $sk);
            $keys = implode(', ', array_unique($sk[1]));
            if ($func === 'require_login') {
                $target = preg_match('/Location:\s*([^\'"]+)/', $body, $lm) ? trim($lm[1]) : '(no redirect found)';
                $finding = 'require_login() defined - checks $_SESSION[' . $keys . ']; redirects to ' . $target . ' and exits when missing';
                $fix = 'OK as a guard. Add session_regenerate_id(true) at login.';
            } else {
                $finding = 'current_tenant_id() defined - returns $_SESSION[' . $keys . ']'
                    . (strpos($body, '(int)') !== false ? ' cast to int' : '')
                    . (preg_match('/:\s*0\s*;/', $body) ? ', or 0 when not logged in' : '');
                $fix = 'OK. Callers must never run tenant queries with tenant 0.';
            }
            pa_add($out, 'auth_trace', $rel, $n, $ctx, $finding, $body, $fix, 'def:' . $func);
        } elseif (preg_match_all('/\b(require_login|current_tenant_id)\s*\(\s*\)/', $line, $mm)) {
            foreach (array_unique($mm[1]) as $fn) {
                if ($fn === 'require_login') {
                    $has_require_login_call = true;
                    $finding = 'require_login() called - session guard runs before page logic';
                } else {
                    $finding = 'current_tenant_id() called - tenant scope taken from the session'
                        . (preg_match('/\$(\w+)\s*=\s*current_tenant_id/', $line, $vm) ? ' into $' . $vm[1] : '');
                }
                pa_add($out, 'auth_trace', $rel, $n, $ctx, $finding, $line, '-', 'call:' . $fn);
            }
        }
        if (preg_match('/\bmd5\s*\(/', $line) && stripos($line, 'pass') !== false) {
            pa_add($out, 'auth_issue', $rel, $n, $ctx, 'Unsalted MD5 password hash', $line, 'Use password_hash() / password_verify().');
        }
        if (!$has_regen && preg_match('/\$_SESSION\[\s*\'user_id\'\s*\]\s*=(?!=)/', $line)) {
            pa_add($out, 'auth_issue', $rel, $n, $ctx, 'Login stores the session without session_regenerate_id() (session fixation)', $line, 'Call session_regenerate_id(true) right after a successful login.');
        }

        // ---- 3. SQL construction + 4. Data isolation ----
        if (preg_match('/\$\w*(?:sql|where)\s*\.?=\s*["\']/i', $line) || preg_match('/["\'](?:SELECT|INSERT|UPDATE|DELETE)\s/', $line)) {
            $stmt = pa_statement($lines, $i);
            $sql_trace[] = array('file' => $rel, 'line' => $n, 'ctx' => $ctx, 'evidence' => pa_mask($stmt));
            if (preg_match('/"[^"]*\$\w+|\.\s*(?:\(\w+\)\s*)?\$\w+|\.\s*\w+\s*\(/', $stmt)) {
                pa_add($out, 'sql', $rel, $n, $ctx, 'SQL built by string concatenation / interpolation (not a prepared statement)', $stmt, 'Use PDO prepared statements with ? or :named placeholders.', 'interp');
            }
            if (preg_match('/\bAND\b[^()]*\bOR\b/', $line)) {
                pa_add($out, 'isolation', $rel, $n, $ctx, 'OR conditions without parentheses after the tenant_id filter - rows from other tenants can match (MED-101 cross-tenant leak)', $line, 'Wrap the OR group: tenant_id = :tenant_id AND (a OR b OR c).', 'or');
            }
            if (preg_match('/\b(FROM|INTO|UPDATE|JOIN)\s+(patients|appointments|invoices|payments|audit_logs)\b/i', $stmt)
                && stripos($stmt, 'tenant_id') === false && strpos($stmt, '$where') === false) {
                pa_add($out, 'isolation', $rel, $n, $ctx, 'Query on a tenant table without tenant_id scope', $stmt, 'Add tenant_id = :tenant_id to the WHERE clause.');
            }
        }
        if (!$is_def && preg_match('/\bdb_escape\s*\(/', $line)) {
            pa_add($out, 'sql', $rel, $n, $ctx, 'Manual escaping with db_escape() (mysql_real_escape_string) instead of parameter binding', $line, 'Bind the value as a PDO parameter.');
        }

        // ---- 5. PHP 8.3 compatibility ----
        foreach ($php83_rules as $r) {
            if (preg_match($r[0], $line)) {
                pa_add($out, 'php83', $rel, $n, $ctx, $r[1], $line, $r[2], $r[3]);
            }
        }
        if ($is_def && $class !== '' && strcasecmp($func, $class) === 0) {
            pa_add($out, 'php83', $rel, $n, $ctx, 'PHP 4-style constructor ' . $func . '() - ignored since PHP 8.0, so it never runs (properties stay null)', $line, 'Rename to __construct().');
        }
        if ($class !== '' && preg_match_all('/\$this->(\w+)\s*=(?![=>])/', $line, $dm)) {
            foreach (array_unique($dm[1]) as $prop) {
                if (!isset($declared[$prop])) {
                    pa_add($out, 'php83', $rel, $n, $ctx, 'Dynamic property $this->' . $prop . ' - deprecated in PHP 8.2', $line, 'Declare the property in the class.');
                }
            }
        }
        if (!empty($null_params) && preg_match_all('/\bcount\s*\(\s*\$(\w+)\s*\)/', $line, $cm)) {
            foreach ($cm[1] as $v) {
                if (isset($null_params[$v])) {
                    pa_add($out, 'php83', $rel, $n, $ctx, 'count($' . $v . ') where $' . $v . ' defaults to null - TypeError in PHP 8.0', $line, 'Default to array() or check is_array() first.');
                }
            }
        }
        if (preg_match_all('/\$_(GET|POST|REQUEST)\[\s*[\'"](\w+)[\'"]\s*\]/', $line, $km, PREG_SET_ORDER)) {
            $unguarded = array();
            foreach ($km as $k) {
                $pattern = preg_quote('$_' . $k[1], '/') . '\[\s*[\'"]' . preg_quote($k[2], '/') . '[\'"]\s*\]';
                if (preg_match('/(isset|empty)\s*\(\s*' . $pattern . '/', $line) || strpos($line, '??') !== false) {
                    continue;
                }
                $unguarded['$_' . $k[1] . "['" . $k[2] . "']"] = true;
            }
            if (!empty($unguarded)) {
                pa_add($out, 'php83', $rel, $n, $ctx, 'Unguarded ' . implode(', ', array_keys($unguarded)) . ' - "Undefined array key" warning in PHP 8 when missing', $line, "Use isset() or ?? (e.g. \$_GET['q'] ?? '').");
            }
        }

        // Update brace depth and leave function / class scope when closed
        $depth += substr_count($line, '{') - substr_count($line, '}');
        if ($func !== '') {
            if ($depth > $func_depth) {
                $func_in = true;
            } elseif ($func_in) {
                $func = ''; $func_in = false; $null_params = array();
            }
        }
        if ($class !== '') {
            if ($depth > $class_depth) {
                $class_in = true;
            } elseif ($class_in) {
                $class = ''; $class_in = false;
            }
        }
    }

    // Entry point without a session check
    if (strpos($rel, 'public/') === 0 && basename($rel) !== 'index.php' && !$has_require_login_call) {
        pa_add($out, 'auth_issue', $rel, 1, '(top level)', 'Entry point never calls require_login() - page is reachable without a session', '', 'Call require_login() before any data access.');
    }
}

/** Scan a log file line by line for plain-text sensitive values. */
function pa_scan_log($rel, $lines, &$out) {
    global $rules, $log_patterns;
    foreach ($lines as $idx => $line) {
        foreach ($log_patterns as $type => $regex) {
            if (preg_match($regex, $line)) {
                pa_add($out, 'pii', $rel, $idx + 1, '-', $rules[$type][0], $line, $rules[$type][1]);
            }
        }
    }
}

/** Answers to the Exercise 02 verification checklist, built from the findings. */
function pa_checklist($findings, $sql_trace, $selected) {
    $out = array();

    // 1. Authentication trace
    $defs = array(); $calls = array();
    foreach ($findings as $f) {
        if (strpos($f['tag'], 'def:') === 0)  { $defs[substr($f['tag'], 4)] = $f['file'] . ':' . $f['line']; }
        if (strpos($f['tag'], 'call:') === 0) { $calls[substr($f['tag'], 5)][] = $f['file'] . ':' . $f['line']; }
    }
    $missing = array();
    if (count($defs) < 2) { $missing[] = 'tick includes/auth.php'; }
    if (count($calls) < 2) { $missing[] = 'tick a page in public/ (e.g. public/patients.php)'; }
    $out[] = (empty($missing) ? '[YES]' : '[NOT COVERED]') . ' 1. Authentication traced (require_login(), current_tenant_id())'
        . (empty($missing) ? '' : ' - ' . implode(' and ', $missing));
    foreach (array('require_login', 'current_tenant_id') as $fn) {
        $out[] = '      ' . str_pad($fn . '()', 20) . ' defined ' . (isset($defs[$fn]) ? $defs[$fn] : '(not scanned)')
            . '  -> called ' . (isset($calls[$fn]) ? implode(', ', $calls[$fn]) : '(not scanned)');
    }

    // 2. SQL in PatientManager::searchPatients()
    $marks = array();
    foreach ($findings as $f) {
        if ($f['tag'] === 'or')     { $marks[$f['file'] . ':' . $f['line']][] = '<- OR without parentheses (cross-tenant leak)'; }
        if ($f['tag'] === 'interp') { $marks[$f['file'] . ':' . $f['line']][] = '<- not parameterised'; }
    }
    $search = array();
    foreach ($sql_trace as $s) {
        if ($s['ctx'] === 'PatientManager::searchPatients()') {
            $key = $s['file'] . ':' . $s['line'];
            $search[] = '      ' . $key . '  ' . $s['evidence'] . (isset($marks[$key]) ? '   ' . implode(' ', $marks[$key]) : '');
        }
    }
    $out[] = (empty($search) ? '[NOT COVERED] 2. SQL in PatientManager::searchPatients() inspected - tick classes/PatientManager.php'
                             : '[YES] 2. SQL in PatientManager::searchPatients() inspected (' . count($search) . ' SQL fragment(s))');
    $out = array_merge($out, $search);

    // 3. PHP 8.3 + data isolation
    $php_selected = false;
    foreach ($selected as $s) {
        if (substr($s, -4) === '.php') { $php_selected = true; }
    }
    $php83 = 0; $loose = 0; $iso = 0;
    foreach ($findings as $f) {
        if ($f['cat'] === 'php83')     { $php83++; }
        if ($f['tag'] === 'loose0')    { $loose++; }
        if ($f['cat'] === 'isolation') { $iso++; }
    }
    $out[] = ($php_selected ? '[YES]' : '[NOT COVERED]') . ' 3. PHP 8.3 syntax/comparison issues and data-isolation issues'
        . ($php_selected ? '' : ' - tick at least one .php file');
    $out[] = '      PHP 8.3 issues: ' . $php83 . ' (loose comparisons with 0: ' . $loose . ')  |  Data-isolation issues: ' . $iso;
    return $out;
}

/** Plain-text report with every finding. */
function pa_report_text($report_rel, $selected, $per_file, $checklist, $grouped) {
    global $categories, $rules;
    $line = str_repeat('=', 78);
    $txt  = "MedCare CRM - Exercise 02 Code Audit (PCI/PII, Auth, SQL, Data isolation, PHP 8.3)\n";
    $txt .= 'Generated : ' . date('Y-m-d H:i:s') . " (Asia/Singapore)\n";
    $txt .= 'Report    : ' . $report_rel . "\n";
    $txt .= 'Files scanned (' . count($selected) . "):\n";
    foreach ($selected as $s) {
        $txt .= '  - ' . str_pad($s, 34) . (isset($per_file[$s]) ? $per_file[$s] : 0) . " finding(s)\n";
    }
    $total = 0;
    foreach ($grouped as $items) { $total += count($items); }
    $txt .= 'Total findings: ' . $total . "\n" . $line . "\nCHECKLIST\n" . implode("\n", $checklist) . "\n";

    $num = 0; $sec = 0;
    foreach ($categories as $cat => $label) {
        $sec++;
        $items = isset($grouped[$cat]) ? $grouped[$cat] : array();
        $txt .= $line . "\n" . $sec . '. ' . $label . ' (' . count($items) . ")\n" . str_repeat('-', 78) . "\n";
        if (empty($items)) {
            $txt .= "  (none)\n";
        }
        foreach ($items as $f) {
            $num++;
            $txt .= '#' . $num . '  ' . $f['file'] . ':' . $f['line'] . '  [' . $f['ctx'] . "]\n";
            $txt .= '    Finding  : ' . $f['finding'] . "\n";
            if ($f['evidence'] !== '') {
                $txt .= '    Evidence : ' . $f['evidence'] . "\n";
            }
            $txt .= '    Fix/Rule : ' . $f['fix'] . "\n";
        }
    }
    $txt .= $line . "\nREDACTION RULES (docs/coding-standards.md s5, docs/architecture.md s2)\n";
    foreach ($rules as $r) {
        $txt .= '  ' . str_pad($r[0], 24) . ': ' . $r[1] . "\n";
    }
    return $txt;
}

// ---------------------------------------------------------------------------
// Selectable files, grouped by folder (this page excluded)
$available = array();
$by_folder = array();
foreach ($folders as $folder) {
    $files = array();
    foreach (array('php', 'log') as $ext) {
        $found = glob($root . '/' . $folder . '/*.' . $ext);
        if (!$found) {
            continue;
        }
        foreach ($found as $path) {
            if (realpath($path) !== realpath(__FILE__)) {
                $files[] = $folder . '/' . basename($path);
            }
        }
    }
    sort($files);
    $by_folder[$folder] = $files;
    $available = array_merge($available, $files);
}

// Only files from the list above are accepted
$posted   = $_SERVER['REQUEST_METHOD'] === 'POST';
$selected = array();
if ($posted && isset($_POST['files']) && is_array($_POST['files'])) {
    foreach ($_POST['files'] as $f) {
        if (is_string($f) && in_array($f, $available, true)) {
            $selected[] = $f;
        }
    }
}
$report_name = ($posted && isset($_POST['report_name']) && is_string($_POST['report_name'])) ? $_POST['report_name'] : '';

$findings  = array();
$sql_trace = array();
$checklist = array();
$grouped   = array();
$per_file  = array();
$message   = '';
$error     = '';

if ($posted && empty($selected)) {
    $error = 'Select at least one file.';
} elseif (!empty($selected)) {
    sort($selected);
    foreach ($selected as $rel) {
        $lines = file($root . '/' . $rel, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            continue;
        }
        if (substr($rel, -4) === '.log') {
            pa_scan_log($rel, $lines, $findings);
        } else {
            pa_scan_php($rel, $lines, $findings, $sql_trace);
        }
    }

    // Group by category, ordered by file, line, scan order
    usort($findings, function ($a, $b) {
        if ($a['file'] !== $b['file']) { return strcmp($a['file'], $b['file']); }
        if ($a['line'] !== $b['line']) { return $a['line'] - $b['line']; }
        return $a['seq'] - $b['seq'];
    });
    foreach ($findings as $f) {
        $grouped[$f['cat']][] = $f;
        $per_file[$f['file']] = isset($per_file[$f['file']]) ? $per_file[$f['file']] + 1 : 1;
    }
    $checklist = pa_checklist($findings, $sql_trace, $selected);

    // Save the report: reports/<name>_<YYYYMMDD_HHMMSS>.txt (never overwrites)
    $safe = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $report_name), 0, 40);
    if ($safe === '') {
        $safe = 'pii_audit';
    }
    $base = $safe . '_' . date('Ymd_His');
    $file = $base . '.txt';
    for ($k = 2; file_exists($report_dir . '/' . $file); $k++) {
        $file = $base . '_' . $k . '.txt';
    }
    if (!is_dir($report_dir)) {
        @mkdir($report_dir, 0775, true);
    }
    $report_rel = 'reports/' . $file;
    $text = pa_report_text($report_rel, $selected, $per_file, $checklist, $grouped);
    if (@file_put_contents($report_dir . '/' . $file, $text) !== false) {
        $message = 'Report saved: ' . $report_rel . ' (' . count($findings) . ' findings)';
    } else {
        $error = 'Could not write ' . $report_rel . ' - check that the reports/ folder is writable. Results are shown below.';
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Code Audit - MedCare CRM</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        table { border-collapse: collapse; margin: 6px 0 18px; }
        th, td { border: 1px solid #999; padding: 4px 8px; text-align: left; vertical-align: top; font-size: 13px; }
        th { background: #eee; }
        code { font-size: 12px; }
        pre { background: #f6f6f6; padding: 10px; overflow-x: auto; font-size: 12px; }
        .folder { display: inline-block; vertical-align: top; margin: 0 30px 10px 0; }
        .ok { color: #070; font-weight: bold; }
        .err { color: #b00; font-weight: bold; }
    </style>
</head>
<body>
    <h1>Exercise 02 Code Audit</h1>
    <p>Tick the files to check, then click <strong>Scan &amp; Save report</strong>. Checks: PCI/PII written to disk,
       authentication trace, SQL construction, data isolation and PHP 8.3 compatibility.
       Files are only read. Evidence is masked - raw values are never shown or saved.</p>

    <form method="post" action="pii_audit.php">
        <p>Report name: <input type="text" name="report_name" maxlength="40" value="<?php echo pa_h($report_name); ?>" placeholder="pii_audit">
           <small>(saved as reports/&lt;name&gt;_&lt;YYYYMMDD_HHMMSS&gt;.txt)</small></p>
        <?php foreach ($by_folder as $folder => $files): ?>
            <div class="folder">
                <strong><?php echo pa_h($folder); ?>/</strong><br>
                <?php foreach ($files as $f): ?>
                    <label><input type="checkbox" name="files[]" value="<?php echo pa_h($f); ?>"<?php echo in_array($f, $selected, true) ? ' checked' : ''; ?>>
                        <?php echo pa_h(basename($f)); ?></label><br>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <p><button type="submit">Scan &amp; Save report</button></p>
    </form>

    <?php if ($message !== ''): ?><p class="ok"><?php echo pa_h($message); ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="err"><?php echo pa_h($error); ?></p><?php endif; ?>

    <?php if (!empty($selected)): ?>
        <h2>Checklist</h2>
        <pre><?php echo pa_h(implode("\n", $checklist)); ?></pre>

        <?php $sec = 0; foreach ($categories as $cat => $label): $sec++; $items = isset($grouped[$cat]) ? $grouped[$cat] : array(); ?>
            <h2><?php echo $sec . '. ' . pa_h($label) . ' (' . count($items) . ')'; ?></h2>
            <?php if (empty($items)): ?>
                <p>None found in the selected files.</p>
            <?php else: ?>
                <table>
                    <tr><th>File:Line</th><th>Context</th><th>Finding</th><th>Evidence (masked)</th><th>Fix / Rule</th></tr>
                    <?php foreach ($items as $f): ?>
                    <tr>
                        <td><code><?php echo pa_h($f['file'] . ':' . $f['line']); ?></code></td>
                        <td><code><?php echo pa_h($f['ctx']); ?></code></td>
                        <td><?php echo pa_h($f['finding']); ?></td>
                        <td><code><?php echo pa_h($f['evidence']); ?></code></td>
                        <td><?php echo pa_h($f['fix']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        <?php endforeach; ?>

        <h2>Redaction rules</h2>
        <table>
            <tr><th>Data type</th><th>Rule</th></tr>
            <?php foreach ($rules as $r): ?>
            <tr><td><?php echo pa_h($r[0]); ?></td><td><?php echo pa_h($r[1]); ?></td></tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</body>
</html>
