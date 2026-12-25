<?php

namespace Plugins\Connector;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ConnectorEndpoint
{
    public function host(string $url, string $field): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (! preg_match('#^https://[a-z0-9.-]+(?::443)?(?:/[a-z0-9_./%+~:@=-]*)?$#iD', $url)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! preg_match('/\.[a-z]{2,}$/D', $host)
            || ! in_array($host, config('kada.connector_allowed_hosts', []), true)) {
            throw ValidationException::withMessages(['settings.'.$field => 'نشانی باید HTTPS و روی دامنهٔ مجاز سرور، بدون پارامتر یا اطلاعات ورود باشد.']);
        }

        return $host;
    }

    public function request(string $url): PendingRequest
    {
        $host = $this->host($url, 'url');
        $addresses = $this->addresses($host);
        if (! extension_loaded('curl') || ! $addresses) {
            throw new RuntimeException('دامنهٔ سرویس در دسترس نیست.');
        }
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                || (int) explode('.', $address)[0] >= 224) {
                throw new RuntimeException('مقصد اتصال عمومی نیست.');
            }
        }

        // Pin the verified address; a second DNS lookup or a proxy could change the destination.
        return Http::acceptJson()->connectTimeout(3)->timeout(8)->withOptions([
            'verify' => true,
            'allow_redirects' => false,
            'decode_content' => false,
            'proxy' => '',
            'curl' => [
                CURLOPT_RESOLVE => [$host.':443:'.$addresses[0]],
                CURLOPT_PROXY => '',
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_MAXFILESIZE => 524288,
            ],
        ]);
    }

    /** @return list<string> */
    protected function addresses(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }
}
