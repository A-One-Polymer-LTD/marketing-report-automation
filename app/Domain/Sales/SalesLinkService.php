<?php
declare(strict_types=1);

final class SalesLinkService
{
    /** Fetch a public HTTPS export. Pin verified IPv4 addresses to prevent DNS rebinding. */
    public static function fetch(string $url): array
    {
        if (!extension_loaded('curl')) throw new InvalidArgumentException('Link imports require the PHP cURL extension. Ask your hosting administrator to enable it.');
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) throw new InvalidArgumentException('Enter a valid HTTPS data link.');
        $p = parse_url($url);
        if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || (isset($p['port']) && $p['port'] !== 443)) {
            throw new InvalidArgumentException('Use a direct HTTPS link on port 443, without a username, password or fragment.');
        }
        $host = strtolower($p['host']);
        if (filter_var($host, FILTER_VALIDATE_IP) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) throw new InvalidArgumentException('Use a public domain name for the data link.');
        $addresses = gethostbynamel($host);
        if (!$addresses) throw new InvalidArgumentException('The data-link hostname could not be resolved to IPv4.');
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                || (int)explode('.', $address)[0] >= 224 || str_starts_with($address, '192.0.0.')
                || str_starts_with($address, '169.254.') || (ip2long($address) >= ip2long('100.64.0.0') && ip2long($address) <= ip2long('100.127.255.255'))) {
                throw new InvalidArgumentException('The data link must resolve only to public internet addresses.');
            }
        }
        $body = ''; $tooLarge = false; $limit = 8 * 1024 * 1024;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '', CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$host . ':443:' . $addresses[0]],
            CURLOPT_HTTPHEADER => ['Accept: application/json, text/csv'],
            CURLOPT_USERAGENT => 'MarketingSalesImporter/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge, $limit): int {
                if (strlen($body) + strlen($chunk) > $limit) { $tooLarge = true; return 0; }
                $body .= $chunk; return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)); curl_close($ch);
        if ($tooLarge) throw new InvalidArgumentException('Link response exceeds 8 MB. Use a smaller export or upload a file.');
        if ($ok === false) throw new InvalidArgumentException('Could not fetch the link within 20 seconds. Check its availability and HTTPS certificate.');
        if ($status >= 300 && $status < 400) throw new InvalidArgumentException('Redirect links are not supported. Paste the final direct CSV or JSON URL.');
        if ($status !== 200) throw new InvalidArgumentException('The source returned HTTP ' . $status . '. Use a link accessible without login.');
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        $first = substr(ltrim($body), 0, 1);
        if ($first === '{' || $first === '[') {
            try { $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR); }
            catch (JsonException $e) { throw new InvalidArgumentException('The link returned invalid JSON.'); }
            if (!is_array($data)) throw new InvalidArgumentException('The link must return invoice rows.');
            if (!array_is_list($data)) {
                if (!empty($data['has_more']) || !empty($data['next']) || !empty($data['next_page']) || !empty($data['next_page_url'])) throw new InvalidArgumentException('This response is paginated. Provide a complete export or submit each page using the POST API.');
                if (!isset($data['rows']) || !is_array($data['rows']) || !array_is_list($data['rows'])) throw new InvalidArgumentException('JSON must be an invoice array or an object containing a rows array in the template format.');
            }
            return ['content' => $body, 'format' => 'json'];
        }
        if ($first === '' || $first === '<' || str_contains($type, 'text/html')) throw new InvalidArgumentException('The link returned an empty response or a webpage. Use a direct CSV or JSON data link.');
        return ['content' => $body, 'format' => 'csv'];
    }
}
