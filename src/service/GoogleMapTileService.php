<?php

/**
 * Peta jalan resmi Google (Map Tiles API). API key hanya dipakai di server dan
 * tidak pernah dikirim ke aplikasi.
 */
class GoogleMapTileService
{
    const BASE_URL = 'https://tile.googleapis.com';

    private $apiKey;

    public function __construct()
    {
        $this->apiKey = trim((string)getenv('HRIS_GOOGLE_MAPS_KEY'));
        $local = __DIR__ . '/../common/google_maps.local.php';
        if ($this->apiKey === '' && file_exists($local)) {
            $config = require $local;
            $this->apiKey = is_array($config) && isset($config['api_key']) ? trim((string)$config['api_key']) : '';
        }
    }

    public function configured()
    {
        return $this->apiKey !== '';
    }

    /** Teks hak cipta untuk area yang terlihat; wajib ditampilkan di peta. */
    public function copyright($zoom, $north, $south, $east, $west)
    {
        $response = $this->withSession('/tile/v1/viewport', array(
            'zoom' => $zoom,
            'north' => $north,
            'south' => $south,
            'east' => $east,
            'west' => $west,
        ));
        $data = json_decode($response['body'], true);
        if (!isset($data['copyright'])) {
            throw new RuntimeException('Respons viewport Google tidak dikenali');
        }
        return (string)$data['copyright'];
    }

    /** Satu gambar peta: body, type, dan cache_control dari Google. */
    public function tile($zoom, $x, $y)
    {
        return $this->withSession('/v1/2dtiles/' . (int)$zoom . '/' . (int)$x . '/' . (int)$y, array());
    }

    private function withSession($path, array $query)
    {
        $response = null;
        foreach (array(false, true) as $renew) {
            $query['session'] = $this->session($renew);
            $response = $this->request($path, $query);
            if ($response['status'] === 200) {
                return $response;
            }
            // Sesi bisa dicabut sebelum kedaluwarsa; buat ulang satu kali.
            if (!in_array($response['status'], array(400, 401, 403), true)) {
                break;
            }
        }
        throw new RuntimeException('Google menolak permintaan peta (HTTP ' . $response['status'] . ')');
    }

    private function session($renew)
    {
        $file = sys_get_temp_dir() . '/hris_google_maps_' . hash('sha256', $this->apiKey) . '.json';
        if (!$renew && is_file($file)) {
            $cache = json_decode((string)file_get_contents($file), true);
            if (isset($cache['session'], $cache['expiry']) && (int)$cache['expiry'] > time() + 300) {
                return $cache['session'];
            }
        }
        $response = $this->request('/v1/createSession', array(), array(
            'mapType' => 'roadmap',
            'language' => 'id-ID',
            'region' => 'ID',
            'scale' => 'scaleFactor2x',
            'highDpi' => true,
        ));
        $data = json_decode($response['body'], true);
        if ($response['status'] !== 200 || empty($data['session'])) {
            throw new RuntimeException('Sesi peta Google gagal dibuat (HTTP ' . $response['status'] . ')');
        }
        if (@file_put_contents($file, json_encode($data), LOCK_EX) !== false) {
            @chmod($file, 0600);
        }
        return $data['session'];
    }

    private function request($path, array $query, array $json = null)
    {
        $query['key'] = $this->apiKey;
        $cacheControl = '';
        $ch = curl_init(self::BASE_URL . $path . '?' . http_build_query($query));
        $options = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$cacheControl) {
                if (stripos($line, 'Cache-Control:') === 0) {
                    $cacheControl = trim(substr($line, 14));
                }
                return strlen($line);
            },
        );
        if ($json !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($json);
            $options[CURLOPT_HTTPHEADER] = array('Content-Type: application/json');
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $result = array(
            'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
            'cache_control' => $cacheControl,
            'body' => $body === false ? '' : $body,
        );
        curl_close($ch);
        return $result;
    }
}
