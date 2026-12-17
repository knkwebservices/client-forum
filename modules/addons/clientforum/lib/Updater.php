<?php
/**
 * lib/Updater.php
 * Update notice and one-click updates. No license key is needed or sent.
 *
 * Notice: once a day reads https://knkws.com/updates/products.json (nothing about the install is sent).
 * Install: asks https://knkws.com/updates/offer.php for the newest signed release, downloads it from
 * download.php, and only puts it in place when its SHA-256 matches and its Ed25519 signature checks out against PUBLIC_KEY.
 * The current files are zipped to _backups first and put back if anything fails.
 * Finish: runs on a fresh page load, so the module's upgrade step runs the new code.
 */

namespace ClientForum;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Updater
{
    const FEED_URL = 'https://knkws.com/updates/products.json';
    const OFFER_URL = 'https://knkws.com/updates/offer.php';
    const RELEASES_URL = 'https://github.com/knkwebservices/client-forum/releases/latest';
    const PUBLIC_KEY = 'ff998e0c2be4da9c406a7515958aa5e065fc77cc3c423a338271e37ae0eb1cad';
    const CHECK_EVERY = 86400;
    const RETRY_AFTER = 21600;
    const MAX_ZIP = 52428800;
    const KEEP_BACKUPS = 2;

    /** @var array see __construct */
    private $c;

    /**
     * @param array $config
     *   key          feed key (whmcs/<key> in products.json and on the update server)
     *   name         shown in messages, e.g. 'Client Forum'
     *   version      installed version
     *   dir          the plugin folder on disk (holds _backups)
     *   roots        zip folder prefix => folder on disk, e.g. ['modules/addons/clientforum/' => dir]
     *   marker       a file every real release has, relative to the plugin folder, e.g. 'lib/Forum.php'
     *   skip         files an update never overwrites, relative to the plugin folder (default none)
     *   load         callable(): array|null   saved state
     *   save         callable(array $state)   save state
     *   upgrade      callable() the module's upgrade step, may throw
     *   enabled      bool, the "update notice" setting (default true)
     */
    public function __construct(array $config)
    {
        $this->c = $config + ['skip' => [], 'enabled' => true, 'upgrade' => null];
    }

    // ---------- notice ----------

    /** Once a day (or now when $force). Never throws. */
    public function check($force = false)
    {
        if (empty($this->c['enabled'])) {
            return;
        }
        try {
            $s = $this->state();
            $wait = empty($s['ok']) ? self::RETRY_AFTER : self::CHECK_EVERY;
            if (!$force && !empty($s['checked']) && time() - (int) $s['checked'] < $wait) {
                return;
            }
            $latest = $this->fetchFeed();
            $s['checked'] = time();
            $s['ok'] = $latest !== null;
            if ($latest !== null) {
                $s['latest'] = $latest;
            }
            $this->saveState($s);
        } catch (\Throwable $e) {
        }
    }

    /** The newer release (version, released, notes, changelog) or null. */
    public function info()
    {
        if (empty($this->c['enabled'])) {
            return null;
        }
        $l = $this->state()['latest'] ?? null;
        return is_array($l) && !empty($l['version']) && version_compare($l['version'], $this->c['version'], '>') ? $l : null;
    }

    public function finishPending()
    {
        $p = (int) ($this->state()['finish_pending'] ?? 0);
        return $p && time() - $p < 3600;
    }

    /** Whether this server lets the plugin update itself (otherwise only the download link shows). */
    public function canInstall()
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || !class_exists('\ZipArchive') || !function_exists('curl_init')) {
            return false;
        }
        foreach (array_unique(array_values($this->c['roots'])) as $dir) {
            if (!is_writable(is_dir($dir) ? $dir : $this->nearestDir($dir))) {
                return false;
            }
        }
        return is_dir($this->c['dir']) && is_writable($this->c['dir']);
    }

    /**
     * HTML for the top of the plugin's staff pages: the finish step (auto-submitted) when an update is
     * halfway, else the "new version" notice with the button. $action: where the forms post; $csrf: hidden token field.
     */
    public function notice($action, $csrf)
    {
        $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
        $form = function ($do, $inner, $inline = true) use ($action, $csrf, $e) {
            return '<form method="post" action="' . $e($action) . '"' . ($inline ? ' style="display:inline"' : '') . '>' . $csrf
                . '<input type="hidden" name="knk_update" value="' . $do . '">' . $inner . '</form>';
        };
        if ($this->finishPending()) {
            return '<div class="alert alert-info">' . $form('finish', '<button class="btn btn-primary btn-sm" id="knk-upd-finish">'
                . $e('Finish the update') . '</button>', false) . '</div><script>document.getElementById("knk-upd-finish").form.submit();</script>';
        }
        $this->check();
        $up = $this->info();
        if (!$up) {
            return '';
        }
        $button = $this->canInstall()
            ? $form('install', '<button class="btn btn-primary btn-sm" onclick="this.disabled=true;this.form.submit();">'
                . $e('Update to ' . $up['version'] . ' now') . '</button>') . ' <span class="text-muted">'
                . $e('Your current files are backed up first.') . '</span> &middot; '
            : '';
        return '<div class="alert alert-info"><strong>' . $e($this->c['name'] . ' ' . $up['version'] . ' is available (you have ' . $this->c['version'] . ').') . '</strong>'
            . ($up['released'] !== '' ? ' <span class="text-muted">(' . $e($up['released']) . ')</span>' : '')
            . ($up['notes'] !== '' ? '<div style="margin-top:4px">' . $e($up['notes']) . '</div>' : '')
            . $this->changelogHtml($up, $e)
            . '<div style="margin-top:8px">' . $button . '<a href="' . $e(self::RELEASES_URL) . '" target="_blank" rel="noopener">'
            . $e('Download it from GitHub') . '</a></div></div>';
    }

    /**
     * Run a posted update action ($post['knk_update'] = install|finish). The controller has already
     * checked the staff login, permission and CSRF token. Returns [type ('message'|'error'), text] or null.
     */
    public function handle(array $post)
    {
        $do = (string) ($post['knk_update'] ?? '');
        if ($do === 'install') {
            try {
                $ver = $this->install();
                return ['message', $this->c['name'] . ' ' . $ver . ' downloaded and checked. Finishing the update...'];
            } catch (\Throwable $e) {
                return ['error', 'The update did not run: ' . $e->getMessage()];
            }
        }
        if ($do === 'finish') {
            try {
                return ['message', $this->c['name'] . ' is updated to ' . $this->finish() . '.'];
            } catch (\Throwable $e) {
                return ['error', 'The update did not run: ' . $e->getMessage()];
            }
        }
        return null;
    }

    // ---------- install ----------

    /** Download, check and put the newest release in place. Returns the new version; throws with a message for staff. */
    public function install()
    {
        if (!$this->canInstall()) {
            throw new \RuntimeException("This server can't update " . $this->c['name'] . ' by itself (it needs write access to its folder and the PHP zip, curl and sodium extensions). Download the update from GitHub instead.');
        }
        @set_time_limit(300);
        $offer = $this->offer();
        if (!version_compare($offer['version'], $this->c['version'], '>')) {
            throw new \RuntimeException('You already have the newest version.');
        }
        if ($offer['min_php'] !== '' && version_compare(PHP_VERSION, $offer['min_php'], '<')) {
            throw new \RuntimeException($this->c['name'] . ' ' . $offer['version'] . ' needs PHP ' . $offer['min_php'] . ' or newer. This server runs PHP ' . PHP_VERSION . '.');
        }
        $tmp = $this->tempDir();
        try {
            $zipPath = $tmp . '/release.zip';
            $this->download($offer, $zipPath);
            $this->verify($offer, $zipPath);
            $files = $this->extract($zipPath, $tmp . '/files');
            foreach ($files as $f) {
                if (!is_writable(is_file($f['dest']) ? $f['dest'] : $this->nearestDir(dirname($f['dest'])))) {
                    throw new \RuntimeException("Can't write " . $f['rel'] . '. Check the folder permissions; nothing was changed.');
                }
            }
            $backup = $this->backup();
            try {
                $this->copyOver($files);
            } catch (\Throwable $e) {
                $this->restore($backup);
                throw new \RuntimeException('Copying the new files failed, so your previous version was put back. Reason: ' . $e->getMessage());
            }
        } finally {
            $this->rmTree($tmp);
        }
        $s = $this->state();
        $s['finish_pending'] = time();
        $s['installed'] = ['version' => $offer['version'], 'from' => $this->c['version'], 'at' => time()];
        $this->saveState($s);
        return $offer['version'];
    }

    /** The module's upgrade step for the new files (call on a fresh page load). Returns the new version. */
    public function finish()
    {
        $s = $this->state();
        $s['finish_pending'] = 0;
        $s['checked'] = 0;
        $this->saveState($s);
        if (is_callable($this->c['upgrade'])) {
            call_user_func($this->c['upgrade']);
        }
        return (string) ($s['installed']['version'] ?? $this->c['version']);
    }

    // ---------- internals ----------

    private function state()
    {
        try {
            $s = call_user_func($this->c['load']);
        } catch (\Throwable $e) {
            $s = null;
        }
        return is_array($s) ? $s : [];
    }

    private function saveState(array $s)
    {
        call_user_func($this->c['save'], $s);
    }

    private function product()
    {
        return 'whmcs/' . $this->c['key'];
    }

    /**
     * "What's new" for every version newer than the installed one, newest first, as an open
     * Changelog box under the notice. Empty when the feed has no changelog for those versions.
     */
    private function changelogHtml(array $up, $e)
    {
        $items = [];
        foreach ((array) ($up['changelog'] ?? []) as $v => $lines) {
            $v = (string) $v;
            if (preg_match('/^\d+\.\d+\.\d+$/', $v) && is_array($lines) && $lines
                && version_compare($v, $this->c['version'], '>') && version_compare($v, $up['version'], '<=')) {
                $items[$v] = $lines;
            }
        }
        if (!$items) {
            return '';
        }
        uksort($items, function ($a, $b) { return version_compare($b, $a); });
        $html = '';
        foreach ($items as $v => $lines) {
            $html .= '<div style="margin-top:6px"><strong>' . $e("What's new in " . $v) . '</strong>'
                . '<ul style="margin:4px 0 0 18px;padding:0">';
            foreach ($lines as $line) {
                $html .= '<li>' . $e($line) . '</li>';
            }
            $html .= '</ul></div>';
        }
        return '<details open style="margin-top:8px"><summary style="cursor:pointer;font-weight:600">'
            . $e('Changelog') . '</summary>' . $html . '</details>';
    }

    /** Changelog from the feed: {"1.2.0": ["line", ...], ...}, plain text only, size-capped. */
    private function cleanChangelog($log)
    {
        $out = [];
        if (!is_array($log)) {
            return $out;
        }
        foreach ($log as $v => $lines) {
            if (count($out) >= 8) {
                break;
            }
            if (!preg_match('/^\d+\.\d+\.\d+$/', (string) $v) || !is_array($lines)) {
                continue;
            }
            $clean = [];
            foreach (array_slice($lines, 0, 15) as $line) {
                $line = mb_substr(trim(strip_tags((string) (is_scalar($line) ? $line : ''))), 0, 200);
                if ($line !== '') {
                    $clean[] = $line;
                }
            }
            if ($clean) {
                $out[(string) $v] = $clean;
            }
        }
        return $out;
    }

    private function fetchFeed()
    {
        $body = $this->request(self::FEED_URL, null, null);
        if ($body === null || $body === '' || strlen($body) > 262144) {
            return null;
        }
        $item = json_decode($body, true)['products']['whmcs'][$this->c['key']] ?? null;
        if (!is_array($item) || !preg_match('/^\d+\.\d+\.\d+$/', (string) ($item['version'] ?? ''))) {
            return null;
        }
        $released = (string) ($item['released'] ?? '');
        return [
            'version' => (string) $item['version'],
            'released' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $released) ? $released : '',
            'notes' => mb_substr(trim(strip_tags((string) ($item['notes'] ?? ''))), 0, 300),
            'changelog' => $this->cleanChangelog($item['changelog'] ?? null),
        ];
    }

    private function offer()
    {
        $o = json_decode((string) $this->request(self::OFFER_URL . '?product=' . rawurlencode($this->product()), null, null), true);
        $version = (string) ($o['version'] ?? '');
        if ($version === '') {
            throw new \RuntimeException('No update is published yet. Try again later.');
        }
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version) || !preg_match('/^[0-9a-f]{64}$/', (string) ($o['sha256'] ?? ''))
            || !preg_match('/^[0-9a-f]{128}$/', (string) ($o['signature'] ?? ''))
            || strpos((string) ($o['download_url'] ?? ''), 'https://knkws.com/') !== 0) {
            throw new \RuntimeException('The update server gave an incomplete answer. Try again later.');
        }
        return [
            'version' => $version,
            'sha256' => $o['sha256'],
            'signature' => $o['signature'],
            'size' => (int) ($o['size'] ?? 0),
            'min_php' => preg_match('/^\d+\.\d+$/', (string) ($o['min_php'] ?? '')) ? $o['min_php'] : '',
            'download_url' => $o['download_url'],
        ];
    }

    private function download(array $offer, $zipPath)
    {
        $fh = fopen($zipPath, 'wb');
        if (!$fh) {
            throw new \RuntimeException("Can't write a temporary file; nothing was changed.");
        }
        $err = $this->request($offer['download_url'], ['product' => $this->product()], $fh);
        fclose($fh);
        if ($err !== '') {
            $j = json_decode((string) @file_get_contents($zipPath), true);
            throw new \RuntimeException(is_array($j) && !empty($j['error']) ? (string) $j['error'] : $err);
        }
    }

    private function verify(array $offer, $zipPath)
    {
        $bad = 'The downloaded file is not a valid ' . $this->c['name'] . ' release, so nothing was changed.';
        $size = (int) filesize($zipPath);
        if ($size < 100 || $size > self::MAX_ZIP || ($offer['size'] && $size !== $offer['size'])) {
            throw new \RuntimeException($bad);
        }
        $digest = hash_file('sha256', $zipPath, true);
        if (!hash_equals($offer['sha256'], bin2hex($digest))) {
            throw new \RuntimeException($bad);
        }
        if (!sodium_crypto_sign_verify_detached(hex2bin($offer['signature']), $digest, hex2bin(self::PUBLIC_KEY))) {
            throw new \RuntimeException('The downloaded file is not signed by K & K Web Services, so nothing was changed.');
        }
    }

    /** Extract only paths under the configured folders; loose top-level files (README, CHANGELOG) are skipped. */
    private function extract($zipPath, $to)
    {
        $bad = 'The downloaded file is not a valid ' . $this->c['name'] . ' release, so nothing was changed.';
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException($bad);
        }
        $main = rtrim($this->c['dir'], '/\\');
        $files = [];
        $hasMarker = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || substr($name, -1) === '/' || strpos($name, '/') === false) {
                continue;
            }
            $prefix = null;
            foreach (array_keys($this->c['roots']) as $p) {
                if (strpos($name, $p) === 0) {
                    $prefix = $p;
                    break;
                }
            }
            $rel = $prefix === null ? '' : substr($name, strlen($prefix));
            if ($prefix === null || strpos($name, '..') !== false || strpos($name, '\\') !== false || strpos($name, "\0") !== false
                || !preg_match('#^[A-Za-z0-9_./ -]+$#', $rel) || preg_match('#(^|/)_backups/#', $rel)) {
                $zip->close();
                throw new \RuntimeException($bad);
            }
            $base = rtrim($this->c['roots'][$prefix], '/\\');
            if ($base === $main && $rel === $this->c['marker']) {
                $hasMarker = true;
            }
            if ($base === $main && in_array($rel, $this->c['skip'], true)) {
                continue;
            }
            $tmp = $to . '/' . md5($prefix) . '/' . $rel;
            if ((!is_dir(dirname($tmp)) && !mkdir(dirname($tmp), 0700, true))
                || ($data = $zip->getFromIndex($i)) === false || file_put_contents($tmp, $data) === false) {
                $zip->close();
                throw new \RuntimeException("Can't write a temporary file; nothing was changed.");
            }
            $files[] = ['tmp' => $tmp, 'dest' => $base . '/' . $rel, 'rel' => $name];
        }
        $zip->close();
        if (!$hasMarker) {
            throw new \RuntimeException($bad);
        }
        return $files;
    }

    private function copyOver(array $files)
    {
        foreach ($files as $f) {
            if ((!is_dir(dirname($f['dest'])) && !mkdir(dirname($f['dest']), 0755, true)) || !copy($f['tmp'], $f['dest'])) {
                throw new \RuntimeException("Can't write " . $f['rel'] . '.');
            }
            @chmod($f['dest'], 0644);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($f['dest'], true);
            }
        }
    }

    /** Zip the module folder (not earlier backups) into _backups/. */
    private function backup()
    {
        $dir = rtrim($this->c['dir'], '/\\') . '/_backups';
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new \RuntimeException("Can't write _backups; nothing was changed.");
        }
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        @file_put_contents($dir . '/index.html', '');
        // random part: the folder is blocked by .htaccess, but nginx ignores that, so names must not be guessable
        $path = $dir . '/' . $this->c['key'] . '-' . $this->c['version'] . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Can't write _backups; nothing was changed.");
        }
        $done = [];
        foreach ($this->c['roots'] as $prefix => $base) {
            $base = rtrim($base, '/\\');
            if (isset($done[$base]) || !is_dir($base)) {
                continue;
            }
            $done[$base] = true;
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
                if ($file->isFile() && strpos($rel, '_backups/') !== 0) {
                    $zip->addFile($file->getPathname(), $prefix . $rel);
                }
            }
        }
        if (!$zip->close()) {
            throw new \RuntimeException("Can't write _backups; nothing was changed.");
        }
        $old = glob($dir . '/' . $this->c['key'] . '-*.zip') ?: [];
        usort($old, function ($a, $b) { return filemtime($b) <=> filemtime($a); });
        foreach (array_slice($old, self::KEEP_BACKUPS) as $f) {
            @unlink($f);
        }
        return $path;
    }

    private function restore($backup)
    {
        $zip = new \ZipArchive();
        if ($zip->open($backup) !== true) {
            return;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            foreach ($this->c['roots'] as $prefix => $base) {
                if (strpos($name, $prefix) === 0) {
                    $dest = rtrim($base, '/\\') . '/' . substr($name, strlen($prefix));
                    if (!is_dir(dirname($dest))) {
                        @mkdir(dirname($dest), 0755, true);
                    }
                    @file_put_contents($dest, $zip->getFromIndex($i));
                    break;
                }
            }
        }
        $zip->close();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private function nearestDir($dir)
    {
        while (!is_dir($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }
        return $dir;
    }

    private function tempDir()
    {
        $base = rtrim(sys_get_temp_dir(), '/\\');
        if (!is_writable($base)) {
            $base = rtrim($this->c['dir'], '/\\') . '/_backups';
        }
        $dir = $base . '/' . $this->c['key'] . '-update-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700, true)) {
            throw new \RuntimeException("Can't write a temporary file; nothing was changed.");
        }
        return $dir;
    }

    private function rmTree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** GET returns the body or null; POST into $sink returns '' or an error message. */
    private function request($url, $post, $sink)
    {
        if (!function_exists('curl_init')) {
            return $sink ? 'cURL is not available' : null;
        }
        $ch = curl_init($url);
        $opt = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => $sink ? 240 : 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'KnK-UpdateCheck/1.0',
        ];
        if ($post !== null) {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = http_build_query($post);
        }
        if ($sink) {
            $opt[CURLOPT_FILE] = $sink;
        } else {
            $opt[CURLOPT_RETURNTRANSFER] = true;
            $opt[CURLOPT_HTTPHEADER] = ['Accept: application/json'];
        }
        curl_setopt_array($ch, $opt);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($sink) {
            if ($body === false) {
                return 'The download failed (' . $cerr . ').';
            }
            return $code === 200 ? '' : 'The download failed (HTTP ' . $code . ').';
        }
        return ($body !== false && $code === 200) ? (string) $body : null;
    }
}
