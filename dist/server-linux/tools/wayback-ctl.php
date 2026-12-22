<?php
/**
 * WayBack14 native Linux server helper.
 *
 * Run with the bundled PHP CLI:
 *   php -n wayback-ctl.php render [--user=NAME --group=NAME]
 *   php -n wayback-ctl.php ping
 *   php -n wayback-ctl.php port
 *   php -n wayback-ctl.php host
 *   php -n wayback-ctl.php cert-path
 *
 * Kept PHP 5.4-style where practical, though this helper is only used by the
 * bundled PHP 8.4 CLI.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$ctl = new WayBackCtl(__DIR__);
exit($ctl->main($argv));

class WayBackCtl
{
    private $serverDir;
    private $distDir;
    private $rootDir;
    private $dataDir;
    private $linuxDir;
    private $runDir;
    private $wwwDir;
    private $confDir;

    public function __construct($toolsDir)
    {
        $this->serverDir = dirname($toolsDir);
        $this->distDir = dirname($this->serverDir);
        $this->rootDir = dirname($this->distDir);
        $this->dataDir = $this->distDir . '/data';
        $this->linuxDir = $this->dataDir . '/linux';
        $this->runDir = $this->linuxDir . '/run';
        $this->wwwDir = $this->distDir . '/www';
        $this->confDir = $this->serverDir . '/conf';
    }

    public function main($argv)
    {
        $action = isset($argv[1]) ? $argv[1] : '';

        if ($action === 'render') {
            $user = '';
            $group = '';
            for ($i = 2; $i < count($argv); $i++) {
                if (strpos($argv[$i], '--user=') === 0) {
                    $user = substr($argv[$i], 7);
                } elseif (strpos($argv[$i], '--group=') === 0) {
                    $group = substr($argv[$i], 8);
                }
            }
            return $this->render($user, $group);
        }
        if ($action === 'ping') {
            $ok = $this->ping($this->port(), 1.5);
            fwrite($ok ? STDOUT : STDERR, $ok ? "ok\n" : "no answer\n");
            return $ok ? 0 : 1;
        }
        if ($action === 'port') {
            echo $this->port() . "\n";
            return 0;
        }
        if ($action === 'host') {
            echo $this->host() . "\n";
            return 0;
        }
        if ($action === 'cert-path') {
            echo $this->dataDir . '/ssl/wayback.crt' . "\n";
            return 0;
        }
        if ($action === 'ssl-dir') {
            echo $this->dataDir . '/ssl' . "\n";
            return 0;
        }
        if ($action === 'hosts-names') {
            foreach ($this->hostNames() as $name) {
                echo $name . "\n";
            }
            return 0;
        }

        fwrite(STDERR, "usage: wayback-ctl.php render|ping|port|host|cert-path|ssl-dir|hosts-names\n");
        return 2;
    }

    private function render($user, $group)
    {
        $port = $this->port();
        $host = $this->host();
        $this->ensureDirs();

        if (!is_file($this->confDir . '/httpd.conf.template')
            || !is_file($this->confDir . '/php.ini.template')) {
            fwrite(STDERR, "Missing server-linux config templates in " . $this->confDir . "\n");
            return 1;
        }

        // Certificate + SSL block.
        $sslBlock = '';
        $cert = $this->dataDir . '/ssl/wayback.crt';
        $key = $this->dataDir . '/ssl/wayback.key';
        $hostFile = $this->dataDir . '/ssl/host.txt';

        $certOk = is_file($cert) && is_file($key);
        if ($certOk) {
            $previous = is_file($hostFile) ? strtolower(trim((string)@file_get_contents($hostFile))) : '';
            if ($previous !== strtolower($host)) {
                $certOk = false;
            }
        }
        if (!$certOk) {
            $note = $this->makeCertificate($host);
            if ($note !== true) {
                $this->logHttps('off: ' . $note);
                $sslBlock = "# HTTPS disabled: " . str_replace(array("\r", "\n"), ' ', $note);
            } else {
                @file_put_contents($hostFile, strtolower($host) . "\n");
                $certOk = true;
            }
        }

        if ($certOk) {
            if ($this->portOpen('127.0.0.1', 443, 0.3)) {
                $this->logHttps('off: port 443 is already used by another program');
                $sslBlock = "# HTTPS disabled: port 443 is already used by another program.";
            } else {
                $thumb = $this->certThumbprint($cert);
                $this->logHttps('ready on 127.0.0.1:443 (native Apache; certificate ' . $thumb . ')');
                $sslBlock = $this->buildSslBlock($cert, $key);
            }
        }

        $userBlock = '';
        if ($user !== '' || $group !== '') {
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', $user)
                || !preg_match('/^[A-Za-z0-9_.-]+$/', $group)) {
                fwrite(STDERR, "Invalid --user/--group value.\n");
                return 1;
            }
            $userBlock = "User " . $user . "\nGroup " . $group;
        }

        $replacements = array(
            '{{SERVER}}' => $this->serverDir,
            '{{DATA}}' => $this->dataDir,
            '{{DOCROOT}}' => $this->wwwDir,
            '{{PORT}}' => (string)$port,
            '{{HOST}}' => $host,
            '{{RUN}}' => $this->runDir,
            '{{USER_BLOCK}}' => $userBlock,
            '{{SSL}}' => $sslBlock,
        );

        $httpd = file_get_contents($this->confDir . '/httpd.conf.template');
        if ($httpd === false) {
            fwrite(STDERR, "Could not read httpd.conf.template\n");
            return 1;
        }
        $httpd = str_replace(array_keys($replacements), array_values($replacements), $httpd);
        $httpd = str_replace(array("\r\n", "\r"), "\n", $httpd);

        $php = file_get_contents($this->confDir . '/php.ini.template');
        if ($php === false) {
            fwrite(STDERR, "Could not read php.ini.template\n");
            return 1;
        }
        $php = str_replace(array_keys($replacements), array_values($replacements), $php);
        $php = str_replace(array("\r\n", "\r"), "\n", $php);

        if (@file_put_contents($this->linuxDir . '/httpd.conf', $httpd) === false) {
            fwrite(STDERR, "Could not write " . $this->linuxDir . "/httpd.conf\n");
            return 1;
        }
        if (@file_put_contents($this->linuxDir . '/php.ini', $php) === false) {
            fwrite(STDERR, "Could not write " . $this->linuxDir . "/php.ini\n");
            return 1;
        }
        return 0;
    }

    private function ensureDirs()
    {
        $dirs = array(
            $this->dataDir,
            $this->dataDir . '/asset',
            $this->dataDir . '/asset-miss',
            $this->dataDir . '/sessions',
            $this->dataDir . '/tmp',
            $this->dataDir . '/ssl',
            $this->dataDir . '/mapcache',
            $this->linuxDir,
            $this->runDir,
        );
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
        }
    }

    private function configPath()
    {
        return $this->distDir . '/config.ini';
    }

    /** Literal INI reader for [general] host/port. */
    private function cfg($section, $key, $default)
    {
        $path = $this->configPath();
        if (!is_file($path)) {
            return $default;
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return $default;
        }
        $inSection = false;
        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '' || $trim[0] === ';' || $trim[0] === '#') {
                continue;
            }
            if ($trim[0] === '[') {
                $inSection = (strcasecmp($trim, '[' . $section . ']') === 0);
                continue;
            }
            if (!$inSection) {
                continue;
            }
            $eq = strpos($trim, '=');
            if ($eq === false) {
                continue;
            }
            if (strcasecmp(trim(substr($trim, 0, $eq)), $key) === 0) {
                $value = trim(substr($trim, $eq + 1));
                $len = strlen($value);
                if ($len >= 2) {
                    $first = $value[0];
                    $last = $value[$len - 1];
                    if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                        $value = substr($value, 1, $len - 2);
                    }
                }
                return $value === '' ? $default : $value;
            }
        }
        return $default;
    }

    private function port()
    {
        $port = (int)$this->cfg('general', 'port', 80);
        if ($port < 1 || $port > 65535) {
            $port = 80;
        }
        return $port;
    }

    private function host()
    {
        $host = trim((string)$this->cfg('general', 'host', 'wayback.ll'));
        if ($host === '') {
            $host = 'wayback.ll';
        }
        return $host;
    }

    private function hostNames()
    {
        $host = $this->host();
        return array(
            $host,
            'www.' . $host,
            'api.' . $host,
            'clientsettings.api.' . $host,
            'assetgame.api.' . $host,
            'logging.service.' . $host,
            'wiki.' . $host,
            $host . '.roblox.com',
            'www.' . $host . '.roblox.com',
        );
    }

    private function buildSslBlock($cert, $key)
    {
        $lines = array();
        $lines[] = '# --- HTTPS for the client DataStore service -------------------------';
        $lines[] = 'Listen 443';
        $lines[] = 'SSLSessionCache none';
        $lines[] = 'SSLSessionTickets off';
        $lines[] = '<VirtualHost _default_:443>';
        $lines[] = '    SSLEngine on';
        $lines[] = '    SSLProtocol all -SSLv3';
        $lines[] = '    SSLCipherSuite ALL:@SECLEVEL=0';
        $lines[] = '    SSLCertificateFile "' . $cert . '"';
        $lines[] = '    SSLCertificateKeyFile "' . $key . '"';
        $lines[] = '    RewriteEngine On';
        $lines[] = '    RewriteRule ^/Setting/QuietGet/([A-Za-z0-9_]+)/?$ /Setting/QuietGet/$1/index.php [L]';
        $lines[] = '    RewriteRule ^/games/?$ /games/index.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/login/v1/?$ /api/login.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/v2/login/?$ /api/login.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/users/account-info/?$ /api/account-info.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/my/balance/?$ /api/balance.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/device/initialize/?$ /mobileapi/initialize [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/persistence/(getV2|set|increment|getSortedValues)/?$ /Persistence/index.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/v1/settings/application/?$ /v1/settings/application.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/v1\\.1/avatar-fetch/?$ /v1.1/avatar-fetch/index.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/asset-thumbnail/json/?$ /asset-thumbnail/json.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/asset-thumbnail/image/?$ /asset-thumbnail/image.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/marketplace/productinfo/?$ /marketplace/productinfo.php [L,NC,QSA]';
        $lines[] = '    RewriteRule ^/Thumbs/([A-Za-z0-9_]+)\\.ashx$ /Thumbs/thumb.php [L,NC,QSA]';
        $lines[] = '</VirtualHost>';
        return implode("\n", $lines) . "\n";
    }

    private function buildOpenSslConfig($host)
    {
        $names = array(
            $host,
            'www.' . $host,
            'api.' . $host,
            'clientsettings.api.' . $host,
            'assetgame.api.' . $host,
            'logging.service.' . $host,
            'wiki.' . $host,
            $host . '.roblox.com',
            'www.' . $host . '.roblox.com',
            '*.' . $host . '.roblox.com',
        );
        $text = "[req]\n";
        $text .= "distinguished_name = dn\n";
        $text .= "x509_extensions = v3\n";
        $text .= "req_extensions = v3\n";
        $text .= "prompt = no\n";
        $text .= "[dn]\n";
        $text .= "CN = " . $host . "\n";
        $text .= "O = WayBack Local\n";
        $text .= "[v3]\n";
        $text .= "basicConstraints = critical,CA:FALSE\n";
        $text .= "keyUsage = critical,digitalSignature,keyEncipherment\n";
        $text .= "extendedKeyUsage = serverAuth\n";
        $text .= "subjectAltName = @alt\n";
        $text .= "[alt]\n";
        foreach ($names as $i => $name) {
            $text .= "DNS." . ($i + 1) . " = " . $name . "\n";
        }
        return $text;
    }

    private function makeCertificate($host)
    {
        if (!function_exists('openssl_pkey_new')) {
            return 'the bundled PHP has no OpenSSL extension';
        }
        $dir = $this->dataDir . '/ssl';
        if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
            return 'could not create ' . $dir;
        }
        $cnf = $dir . '/openssl.cnf';
        if (@file_put_contents($cnf, $this->buildOpenSslConfig($host)) === false) {
            return 'could not write ' . $cnf;
        }
        $opts = array('config' => $cnf, 'digest_alg' => 'sha256');
        $pkey = @openssl_pkey_new(array(
            'config' => $cnf,
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'digest_alg' => 'sha256',
        ));
        if ($pkey === false) {
            return 'openssl could not create the private key';
        }
        $csr = @openssl_csr_new(array('commonName' => $host, 'organizationName' => 'WayBack Local'), $pkey, $opts);
        if ($csr === false) {
            return 'openssl could not create the certificate request';
        }
        $x509 = @openssl_csr_sign($csr, null, $pkey, 3650, $opts, random_int(1, 0x7fffffff));
        if ($x509 === false) {
            return 'openssl could not sign the certificate';
        }
        $certPem = '';
        $keyPem = '';
        if (!openssl_x509_export($x509, $certPem) || !openssl_pkey_export($pkey, $keyPem, null, $opts)) {
            return 'openssl could not export the certificate';
        }
        if (@file_put_contents($dir . '/wayback.key', $keyPem) === false) {
            return 'could not write wayback.key';
        }
        @chmod($dir . '/wayback.key', 0600);
        if (@file_put_contents($dir . '/wayback.crt', $certPem) === false) {
            return 'could not write wayback.crt';
        }
        return true;
    }

    private function certThumbprint($certPath)
    {
        $pem = @file_get_contents($certPath);
        if ($pem === false) {
            return '';
        }
        $der = @base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));
        if ($der === false || $der === '') {
            return '';
        }
        return strtoupper(sha1($der));
    }

    private function logHttps($line)
    {
        $path = $this->dataDir . '/https.log';
        @file_put_contents(
            $path,
            date('Y-m-d H:i:s') . '  ' . $line . "\n",
            FILE_APPEND
        );
    }

    private function portOpen($host, $port, $timeout)
    {
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    private function ping($port, $timeout)
    {
        $url = 'http://127.0.0.1:' . $port . '/api/launcher.php?action=ping';
        $ctx = stream_context_create(array(
            'http' => array(
                'timeout' => $timeout,
                'ignore_errors' => true,
                'header' => "Connection: close\r\n",
            ),
        ));
        $body = @file_get_contents($url, false, $ctx);
        return is_string($body) && strpos($body, '"ok":true') !== false;
    }
}
