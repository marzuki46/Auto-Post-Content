<?php
defined('ABSPATH') || exit;

class APCAI_AI_Client {

    const HYBRID_FAILOVER_TTL = 900; // Detik (15 menit) cooldown provider yang gagal sebelum dicoba lebih dulu lagi
    const DEFAULT_TIMEOUT = 60;      // Detik. 180 detik terlalu lama untuk cron (2 provider = 6 menit).
    const PERMANENT_OPTION = 'apcai_ai_permanent_error'; // option array: provider => detail error permanen
    const MIN_CONTENT_WORDS = 300; // referensi; aktif hanya jika ai_min_words > 0
    const SCORE_OPTION = 'apcai_ai_model_scores'; // option: provider|role|model => ['score'=>int,'down_at'=>int]
    const SCORE_TTL    = 900; // 15 menit cooldown model gagal sebelum naik lagi

    /**
     * Ambang kata. v1.6.5: 0 (default) = MATI, respons 200 apa pun diterima.
     */
    private static function min_content_words($settings) {
        return max(0, (int) ($settings['ai_min_words'] ?? 0));
    }

    /** Baca peta skor model. */
    public static function get_model_scores(): array {
        $all = get_option(self::SCORE_OPTION, []);
        return is_array($all) ? $all : [];
    }

    private static function score_key($provider, $role, $model): string {
        return $provider . '|' . $role . '|' . $model;
    }

    /** Urutkan kandidat: sehat + skor tertinggi dulu; yang sedang cooldown ke belakang. */
    private static function order_candidates_by_score(array $candidates, $provider, $role, $now): array {
        $all = self::get_model_scores();
        usort($candidates, function ($a, $b) use ($all, $provider, $role, $now) {
            $ka = $all[self::score_key($provider, $role, $a)] ?? [];
            $kb = $all[self::score_key($provider, $role, $b)] ?? [];
            $down_a = !empty($ka['down_at']) && ($now - (int) $ka['down_at']) < self::SCORE_TTL ? 1 : 0;
            $down_b = !empty($kb['down_at']) && ($now - (int) $kb['down_at']) < self::SCORE_TTL ? 1 : 0;
            $score_a = (int) ($ka['score'] ?? 0);
            $score_b = (int) ($kb['score'] ?? 0);
            // Sehat dulu, lalu skor tertinggi, lalu urutan asli (stable-ish).
            return [$down_a, -$score_a] <=> [$down_b, -$score_b];
        });
        return $candidates;
    }

    private static function record_model_result($provider, $role, $model, bool $success): void {
        $all = self::get_model_scores();
        $key = self::score_key($provider, $role, $model);
        $cur = $all[$key] ?? ['score' => 0, 'down_at' => 0];
        if ($success) {
            $cur['score'] = min(100, (int) $cur['score'] + 1);
            $cur['down_at'] = 0;
        } else {
            $cur['score'] = max(-20, (int) $cur['score'] - 2);
            $cur['down_at'] = time();
        }
        $all[$key] = $cur;
        update_option(self::SCORE_OPTION, $all, false);
    }

    /** Reset skor & cooldown (dipakai tombol Uji Koneksi / setelah user simpan setting). */
    public static function clear_model_scores(): void {
        delete_option(self::SCORE_OPTION);
    }

    /**
     * Ambil daftar model fallback untuk satu provider/role dari setting (dipisah koma).
     */
    private static function get_model_fallbacks($provider, $settings, $role = 'writer') {
        $key = ($provider === 'gemini') ? 'gemini_model_' . $role . '_fallback' : 'model_' . $role . '_fallback';
        $raw = (string) ($settings[$key] ?? '');
        if (trim($raw) === '') {
            return [];
        }
        $models = array_map('trim', explode(',', $raw));
        $models = array_values(array_filter($models, static fn($m) => $m !== ''));
        return array_slice($models, 0, 5); // batasi maksimal 5 per percobaan
    }

    /** Hitung kata dari teks hasil AI (tag HTML ikut dibersihkan). */
    public static function count_words($text): int {
        return str_word_count(strip_tags((string) $text));
    }

    /**
     * Klasifikasi kegagalanprovider.
     * - permanent: kredensial/model salah (401/403/404/model not found). Tidak ada gunanya di-retry
     *   berulang tiap 15 menit; butuh intervensi user lewat halaman Settings.
     * - transient: 429/5xx/timeout. Masuk cooldown HYBRID_FAILOVER_TTL lalu dicoba lagi.
     */
    public static function classify_error($error_code, $message = '') {
        $permanent_codes = [400, 401, 402, 403, 404, 422];
        if (in_array((int) $error_code, $permanent_codes, true)) {
            return 'permanent';
        }
        $msg = strtolower((string) $message);
        foreach (['invalid api key', 'incorrect api key', 'unauthorized', 'forbidden', 'not found', 'does not exist', 'model not found', 'invalid model'] as $needle) {
            if (str_contains($msg, $needle)) {
                return 'permanent';
            }
        }
        return 'transient';
    }

    /** Tandai provider mengalami error permanen (model/key rusak). */
    public static function mark_permanent_error($provider, $detail) {
        $all = get_option(self::PERMANENT_OPTION, []);
        if (!is_array($all)) {
            $all = [];
        }
        $all[$provider] = [
            'message' => substr((string) $detail, 0, 500),
            'at'      => current_time('mysql'),
        ];
        update_option(self::PERMANENT_OPTION, $all, false);
    }

    /** Hapus tanda error permanen setelah user memperbaiki kredensial/model. */
    public static function clear_permanent_error($provider = '') {
        if ($provider === '') {
            delete_option(self::PERMANENT_OPTION);
            return;
        }
        $all = get_option(self::PERMANENT_OPTION, []);
        if (is_array($all) && isset($all[$provider])) {
            unset($all[$provider]);
            update_option(self::PERMANENT_OPTION, $all, false);
        }
    }

    /** Ambil daftar error permanen (untuk banner di Settings). */
    public static function get_permanent_errors() {
        $all = get_option(self::PERMANENT_OPTION, []);
        return is_array($all) ? $all : [];
    }

    /**
     * Resolve konfigurasi satu provider (endpoint, API key, model) berdasarkan role.
     * Role: 'writer' | 'planner'.
     */
    private static function resolve_provider_config($provider, $settings, $role = 'writer', $model = '') {
        $role      = ($role === 'planner') ? 'planner' : 'writer';
        $is_hybrid = (($settings['ai_provider'] ?? 'ninerouter') === 'hybrid');

        if ($provider === 'gemini') {
            $api_key = trim($settings['gemini_api_key'] ?? '');
            if (empty($api_key)) {
                return new WP_Error('missing_gemini_key', __('Google Gemini API Key belum diisi.', 'auto-post-content'));
            }

            $default_gemini = ($role === 'planner') ? 'gemini-2.5-flash' : 'gemini-2.0-flash';

            if (!empty($model)) {
                // v1.6.4: override model (dipakai daftar fallback di mode hybrid).
                $gemini_model = trim((string) $model);
            } elseif ($is_hybrid) {
                // Mode kombinasi: model Gemini diambil dari field khusus Gemini Direct
                $gemini_model = trim((string) ($settings['gemini_model_' . $role] ?? ''));
                if ($gemini_model === '') {
                    $gemini_model = $default_gemini;
                }
            } else {
                $gemini_model = trim((string) ($settings['gemini_model_' . $role] ?? ''));
                if ($gemini_model === '') {
                    $gemini_model = $default_gemini;
                }
            }

            // Bersihkan prefix jika ada (contoh: google/gemini-2.5-pro -> gemini-2.5-pro)
            $gemini_model = preg_replace('/^google\//i', '', trim($gemini_model));

            return [
                'id'       => 'gemini',
                'label'    => 'Google Gemini Direct',
                'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
                'api_key'  => $api_key,
                'model'    => $gemini_model,
            ];
        }

        $base_url = rtrim($settings['ninerouter_url'] ?? '', '/');
        $api_key  = trim($settings['ninerouter_key'] ?? '');

        if (empty($base_url)) {
            return new WP_Error('missing_url', __('URL Endpoint 9Router belum dikonfigurasi.', 'auto-post-content'));
        }

        $router_model = trim((string) $model);
        if ($router_model === '') {
            $router_model = trim((string) ($settings['model_' . $role] ?? ''));
        }
        if ($router_model === '') {
            $router_model = ($role === 'planner') ? 'openai/gpt-4o-mini' : 'openai/gpt-4o';
        }

        return [
            'id'       => 'ninerouter',
            'label'    => '9Router',
            'endpoint' => $base_url . '/v1/chat/completions',
            'api_key'  => $api_key,
            'model'    => $router_model,
        ];
    }

    /**
     * Urutan provider mode kombinasi: provider yang sehat didahulukan,
     * provider yang baru gagal (token habis/limit/error) dipindah ke belakang.
     */
    private static function get_hybrid_order() {
        $order = ['ninerouter', 'gemini'];
        $permanent = self::get_permanent_errors();
        $down  = [];
        foreach ($order as $pid) {
            // Provider dengan error permanen (model/key 401/403/404) dilewati total.
            // Tidak ada gunanya dicoba tiap 15 menit — butuh ganti model/key di Settings.
            $down[$pid] = isset($permanent[$pid]) ? 2 : ((int) (bool) get_transient('apcai_ai_down_' . $pid));
        }
        usort($order, static function ($a, $b) use ($down) {
            return $down[$a] <=> $down[$b];
        });
        return $order;
    }

    /**
     * Kirim request chat ke satu provider.
     */
    private static function provider_request($config, $messages, $temperature) {
        $body = [
            'model'       => $config['model'],
            'messages'    => $messages,
            'temperature' => (float) $temperature,
            'stream'      => false,
        ];

        $headers = [
            'Content-Type' => 'application/json',
        ];
        if (!empty($config['api_key'])) {
            $headers['Authorization'] = 'Bearer ' . $config['api_key'];
        }

        $provider_name = $config['label'];
        $settings      = get_option('apcai_settings', []);
        $timeout       = max(15, min(180, (int) ($settings['ai_request_timeout'] ?? self::DEFAULT_TIMEOUT)));

        $response = wp_remote_post($config['endpoint'], [
            'headers'     => $headers,
            'body'        => wp_json_encode($body),
            'timeout'     => $timeout,
            'data_format' => 'body',
        ]);

        if (is_wp_error($response)) {
            return new WP_Error('http_request_failed', $provider_name . ': ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $raw_body = trim(wp_remote_retrieve_body($response));

        if ($code < 200 || $code >= 300) {
            $err_data = json_decode($raw_body, true);
            $detail = '';
            $inner_code = 0;
            if (isset($err_data['error']['message'])) {
                $detail = $err_data['error']['message'];
                $inner_code = (int) ($err_data['error']['code'] ?? 0);
            } elseif (isset($err_data['message'])) {
                $detail = $err_data['message'];
                $inner_code = (int) ($err_data['code'] ?? 0);
            } else {
                $detail = substr($raw_body, 0, 300);
            }

            // 9Router sering membalas HTTP 503 dengan body berisi [404] NOT_FOUND dari upstream.
            // Itu error permanen (model tidak tersedia), bukan beban sesaat — deteksi dari body.
            $combined = $detail . ' ' . $raw_body;
            $kind = self::classify_error($inner_code ?: $code, $combined);
            $err = new WP_Error('api_http_error', "API Error (HTTP $code) dari {$provider_name}: $detail");
            $err->apcai_kind = $kind;
            $err->apcai_code = $inner_code ?: $code;
            return $err;
        }

        // Dukungan respons Server-Sent Events (SSE chunk data: { ... } atau \r\n)
        if (preg_match('/(?:^|\n)data:\s*\{/', $raw_body)) {
            $lines = preg_split('/\r\n|\r|\n/', $raw_body);
            $full_content = '';
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line) || $line === 'data: [DONE]' || $line === '[DONE]') continue;
                if (str_starts_with($line, 'data:')) {
                    $json_str = trim(substr($line, 5));
                    $chunk = json_decode($json_str, true);
                    if (isset($chunk['choices'][0]['delta']['content'])) {
                        $full_content .= $chunk['choices'][0]['delta']['content'];
                    } elseif (isset($chunk['choices'][0]['text'])) {
                        $full_content .= $chunk['choices'][0]['text'];
                    } elseif (isset($chunk['choices'][0]['message']['content'])) {
                        $full_content .= $chunk['choices'][0]['message']['content'];
                    }
                }
            }
            if ($full_content !== '') {
                return $full_content;
            }
        }

        $json = json_decode($raw_body, true);
        if (!$json) {
            return new WP_Error('invalid_json', "Format response {$provider_name} tidak valid (bukan JSON): " . substr($raw_body, 0, 200));
        }

        if (isset($json['error'])) {
            $err_msg = is_array($json['error']) ? ($json['error']['message'] ?? wp_json_encode($json['error'])) : $json['error'];
            return new WP_Error('api_error', "{$provider_name} Error: $err_msg");
        }

        if (!isset($json['choices'][0]['message']['content'])) {
            return new WP_Error('invalid_json', 'Respon AI tidak memiliki atribut choices/content. Respon: ' . substr($raw_body, 0, 200));
        }

        return $json['choices'][0]['message']['content'];
    }

    /**
     * Kirim chat ke provider AI.
     * Mode 'hybrid': coba 9Router & Gemini bergantian otomatis (failover dua arah) saat token habis/error.
     * Parameter $role ('writer'|'planner') dipakai untuk memilih model per provider di mode hybrid.
     */
    public static function chat($system_prompt, $user_prompt, $model = '', $temperature = 0.7, $role = 'writer') {
        $settings    = get_option('apcai_settings', []);
        $ai_provider = $settings['ai_provider'] ?? 'ninerouter';

        $messages = [];
        if (!empty($system_prompt)) {
            $messages[] = ['role' => 'system', 'content' => $system_prompt];
        }
        $messages[] = ['role' => 'user', 'content' => $user_prompt];

        if ($ai_provider === 'hybrid') {
            $errors = [];
            $permanent = self::get_permanent_errors();
            foreach (self::get_hybrid_order() as $pid) {
                // Provider dengan error permanen (model/key rusak) tidak dicoba sama sekali.
                if (isset($permanent[$pid])) {
                    $errors[] = $pid . ': DINONAKTIFKAN (error permanen — ' . $permanent[$pid]['message'] . ')';
                    continue;
                }

                // v1.6.5: kandidat diurutkan oleh skor adaptif (model terbaik lebih dulu).
                $candidates = self::order_candidates_by_score(
                    array_merge(['__primary__'], self::get_model_fallbacks($pid, $settings, $role)),
                    $pid,
                    $role,
                    time()
                );
                $total_models    = count($candidates);
                $permanent_count = 0;
                $any_success     = false;

                foreach ($candidates as $candidate) {
                    $override = ($candidate === '__primary__') ? '' : $candidate;
                    $config = self::resolve_provider_config($pid, $settings, $role, $override);
                    if (is_wp_error($config)) {
                        $errors[] = $config->get_error_message();
                        $permanent_count++; // konfigurasi tidak valid = permanen untuk model ini
                        continue;
                    }

                    $model_name = $config['model'];
                    $result = self::provider_request($config, $messages, $temperature);
                    if (is_wp_error($result)) {
                        $kind = $result->apcai_kind ?? self::classify_error(0, $result->get_error_message());
                        $errors[] = $config['label'] . ' [' . $model_name . ']: ' . $result->get_error_message();
                        if ($kind === 'permanent') {
                            $permanent_count++;
                        }
                        self::record_model_result($pid, $role, $model_name, false);
                        continue;
                    }

                    // v1.6.5: respons 200 diterima apa pun panjangnya. Quality gate
                    // HANYA aktif jika user men-set ai_min_words > 0.
                    $min_words = self::min_content_words($settings);
                    if ($min_words > 0) {
                        $words = self::count_words($result);
                        if ($words < $min_words) {
                            $errors[] = $config['label'] . ' [' . $model_name . ']: hasil hanya ' . $words . ' kata (< ' . $min_words . ')';
                            self::record_model_result($pid, $role, $model_name, false);
                            continue;
                        }
                    }

                    // Sukses: naikkan skor model, pulihkan provider.
                    self::record_model_result($pid, $role, $model_name, true);
                    $any_success = true;
                    delete_transient('apcai_ai_down_' . $pid);
                    self::clear_permanent_error($pid);
                    return $result;
                }

                // Tandai provider permanen HANYA jika semua model gagal permanen.
                // Kalau ada yang sukses tapi kena quality gate, cukup cooldown, bukan permanen.
                if ($permanent_count >= $total_models && !$any_success) {
                    self::mark_permanent_error($pid, implode(' | ', $errors));
                } else {
                    set_transient('apcai_ai_down_' . $pid, implode(' | ', $errors), self::HYBRID_FAILOVER_TTL);
                }
            }

            $suffix = self::min_content_words($settings) > 0 ? ' atau konten < ' . self::min_content_words($settings) . ' kata' : '';
            return new WP_Error('all_ai_providers_failed', 'Semua provider AI gagal' . $suffix . '. ' . implode(' | ', $errors));
        }

        $pid    = ($ai_provider === 'gemini') ? 'gemini' : 'ninerouter';
        $config = self::resolve_provider_config($pid, $settings, $role, $model);
        if (is_wp_error($config)) {
            return $config;
        }

        $result = self::provider_request($config, $messages, $temperature);
        if (is_wp_error($result)) {
            $kind = $result->apcai_kind ?? self::classify_error(0, $result->get_error_message());
            if ($kind === 'permanent') {
                self::mark_permanent_error($pid, $result->get_error_message());
            }
        } else {
            self::clear_permanent_error($pid);
        }
        return $result;
    }

    public static function extract_ideas($raw): array {
        $s = trim($raw);
        $s = preg_replace('/^```(?:json)?\s*/i', '', $s);
        $s = preg_replace('/\s*```$/', '', $s);
        $s = trim($s);

        $parsed = json_decode($s, true);
        if ($parsed === null) {
            $start = false;
            $start_arr = strpos($s, '[');
            $start_obj = strpos($s, '{');
            if ($start_arr !== false && ($start_obj === false || $start_arr < $start_obj)) {
                $start = $start_arr;
                $end = strrpos($s, ']');
            } elseif ($start_obj !== false) {
                $start = $start_obj;
                $end = strrpos($s, '}');
            }

            if ($start !== false && !empty($end) && $end > $start) {
                $slice = substr($s, $start, $end - $start + 1);
                $slice = preg_replace('/,\s*([\]}])/m', '$1', $slice);
                $parsed = json_decode($slice, true);
            }
        }

        if (empty($parsed)) {
            return [];
        }

        // Jika dibungkus dalam object { "topics": [...] } atau { "ideas": [...] }
        if (isset($parsed['topics']) && is_array($parsed['topics'])) {
            return $parsed['topics'];
        }
        if (isset($parsed['ideas']) && is_array($parsed['ideas'])) {
            return $parsed['ideas'];
        }
        if (isset($parsed['data']) && is_array($parsed['data'])) {
            return $parsed['data'];
        }

        return is_array($parsed) ? $parsed : [];
    }

    public static function extract_json($raw) {
        $s = trim($raw);
        $s = preg_replace('/^```(?:json)?\s*/i', '', $s);
        $s = preg_replace('/\s*```$/', '', $s);
        $s = trim($s);

        // Percobaan 1: decode langsung
        $decoded = json_decode($s, true);
        if ($decoded !== null) {
            return $decoded;
        }

        // Percobaan 2: potong substring antara { dan }
        $start_obj = strpos($s, '{');
        $end_obj   = strrpos($s, '}');
        if ($start_obj !== false && $end_obj !== false && $end_obj > $start_obj) {
            $slice = substr($s, $start_obj, $end_obj - $start_obj + 1);
            $slice = preg_replace('/,\s*([\]}])/m', '$1', $slice);
            $decoded = json_decode($slice, true);
            if ($decoded !== null) {
                return $decoded;
            }
        }

        // Percobaan 3: array list [ ... ]
        $start_arr = strpos($s, '[');
        $end_arr   = strrpos($s, ']');
        if ($start_arr !== false && $end_arr !== false && $end_arr > $start_arr) {
            $slice = substr($s, $start_arr, $end_arr - $start_arr + 1);
            $slice = preg_replace('/,\s*([\]}])/m', '$1', $slice);
            $decoded = json_decode($slice, true);
            if ($decoded !== null) {
                return $decoded;
            }
        }

        // Percobaan 4: Penanganan JSON terpotong (Truncated JSON Recovery)
        if ($start_obj !== false) {
            $incomplete = substr($s, $start_obj);
            // Tutup string yang terbuka dan kurung kurawal
            $repaired = rtrim($incomplete, " \t\n\r,");
            $quotes_count = substr_count($repaired, '"') - substr_count($repaired, '\"');
            if ($quotes_count % 2 !== 0) {
                $repaired .= '"';
            }
            $open_braces = substr_count($repaired, '{') - substr_count($repaired, '}');
            for ($i = 0; $i < $open_braces; $i++) {
                $repaired .= '}';
            }
            $decoded = json_decode($repaired, true);
            if ($decoded !== null && is_array($decoded)) {
                return $decoded;
            }
        }

        // Percobaan 5: Ekstraksi fallback berbasis Regex jika json_decode tetap gagal
        if (preg_match('/"title"\s*:\s*"([^"]+)"/i', $s, $m_title)) {
            $fallback = [
                'title'           => $m_title[1],
                'slug'            => sanitize_title($m_title[1]),
                'seo_title'       => $m_title[1],
                'seo_description' => '',
                'excerpt'         => '',
                'keywords'        => [],
                'content_md'      => '',
            ];

            if (preg_match('/"seo_title"\s*:\s*"([^"]+)"/i', $s, $m)) $fallback['seo_title'] = $m[1];
            if (preg_match('/"seo_description"\s*:\s*"([^"]+)"/i', $s, $m)) $fallback['seo_description'] = $m[1];
            if (preg_match('/"excerpt"\s*:\s*"([^"]+)"/i', $s, $m)) $fallback['excerpt'] = $m[1];
            if (preg_match('/"content_md"\s*:\s*"(.*)/is', $s, $m_content)) {
                $content = $m_content[1];
                // Hapus penutup json jika ada di akhir
                $content = preg_replace('/"\s*}\s*$/s', '', $content);
                $content = str_replace(['\n', '\r', '\"', '\/'], ["\n", "\r", '"', '/'], $content);
                $fallback['content_md'] = trim($content);
            }

            if (!empty($fallback['title']) && !empty($fallback['content_md'])) {
                return $fallback;
            }
        }

        $snippet = substr($raw, 0, 200);
        return new WP_Error('json_parse_failed', "Gagal membaca format JSON dari respon AI. Cuplikan teks: \"$snippet\"");
    }

    /**
     * Uji koneksi satu provider tertentu (daftar model + mini chat completion).
     */
    private static function test_provider_connection($provider, $settings) {
        if ($provider === 'gemini') {
            $api_key = trim($settings['gemini_api_key'] ?? '');
            if (empty($api_key)) {
                return new WP_Error('missing_gemini_key', __('Google Gemini API Key belum diisi.', 'auto-post-content'));
            }

            // Uji model list dari Google AI Studio API
            $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . urlencode($api_key);
            $response = wp_remote_get($endpoint, ['timeout' => 30]);

            if (is_wp_error($response)) {
                return $response;
            }

            $code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            if ($code < 200 || $code >= 300) {
                $err_data = json_decode($body, true);
                $msg = $err_data['error']['message'] ?? substr($body, 0, 200);
                return new WP_Error('gemini_error', "Koneksi Google Gemini Gagal (HTTP $code): $msg");
            }

            $data = json_decode($body, true);
            $models = [];
            if (isset($data['models']) && is_array($data['models'])) {
                foreach ($data['models'] as $m) {
                    if (isset($m['name'])) {
                        $models[] = str_replace('models/', '', $m['name']);
                    }
                }
            }

            $config = self::resolve_provider_config('gemini', $settings, 'writer', (string) ($settings['model_writer'] ?? ''));
            if (is_wp_error($config)) {
                $chat_reply = 'Peringatan Chat: ' . $config->get_error_message();
            } else {
                $test_chat = self::provider_request($config, [['role' => 'user', 'content' => 'Balas satu kata saja: OK']], 0.1);
                $chat_reply = is_wp_error($test_chat) ? ('Peringatan Chat: ' . $test_chat->get_error_message()) : trim($test_chat);
            }

            return [
                'provider' => 'Google Gemini Direct',
                'models'   => $models,
                'reply'    => $chat_reply,
                'count'    => count($models),
            ];
        }

        $base_url = rtrim($settings['ninerouter_url'] ?? '', '/');
        $api_key  = $settings['ninerouter_key'] ?? '';

        if (empty($base_url)) {
            return new WP_Error('missing_url', __('URL Endpoint 9Router belum diisi.', 'auto-post-content'));
        }

        $endpoint = $base_url . '/v1/models';
        $headers = [];
        if (!empty($api_key)) {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }

        $response = wp_remote_get($endpoint, [
            'headers' => $headers,
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code < 200 || $code >= 300) {
            $err_data = json_decode($body, true);
            $msg = $err_data['error']['message'] ?? $err_data['message'] ?? substr($body, 0, 200);
            return new WP_Error('http_error', "Koneksi gagal (HTTP $code): $msg");
        }

        $data = json_decode($body, true);
        $models = [];
        if (isset($data['data']) && is_array($data['data'])) {
            foreach ($data['data'] as $m) {
                if (isset($m['id'])) {
                    $models[] = $m['id'];
                }
            }
        }

        // Test mini completion untuk memastikan API key dan model benar-benar bisa generate teks
        $config = self::resolve_provider_config('ninerouter', $settings, 'writer', (string) ($settings['model_writer'] ?? ''));
        if (is_wp_error($config)) {
            $chat_reply = 'Peringatan Model Chat: ' . $config->get_error_message();
        } else {
            $test_chat = self::provider_request($config, [['role' => 'user', 'content' => 'Balas satu kata saja: OK']], 0.1);
            $chat_reply = is_wp_error($test_chat) ? ('Peringatan Model Chat: ' . $test_chat->get_error_message()) : trim($test_chat);
        }

        return [
            'provider' => '9Router Gateway',
            'models'   => $models,
            'reply'    => $chat_reply,
            'count'    => count($models),
        ];
    }

    public static function test_connection() {
        $settings    = get_option('apcai_settings', []);
        $ai_provider = $settings['ai_provider'] ?? 'ninerouter';

        if ($ai_provider !== 'hybrid') {
            $provider = ($ai_provider === 'gemini') ? 'gemini' : 'ninerouter';
            return self::test_provider_connection($provider, $settings);
        }

        // Mode kombinasi: uji kedua provider lalu laporkan status masing-masing
        $labels = [
            'ninerouter' => '9Router',
            'gemini'     => 'Gemini Direct',
        ];
        $summary_parts = [];
        $replies       = [];
        $total_models  = 0;
        $ok_count      = 0;
        $models_by_provider = []; // v1.6.4: untuk dropdown model aktif di Settings

        foreach (['ninerouter', 'gemini'] as $pid) {
            $res = self::test_provider_connection($pid, $settings);
            if (is_wp_error($res)) {
                $summary_parts[] = $labels[$pid] . ': GAGAL (' . $res->get_error_message() . ')';
                continue;
            }
            $ok_count++;
            $count = (int) ($res['count'] ?? 0);
            $total_models += $count;
            $models_by_provider[$pid] = array_values(array_map('strval', (array) ($res['models'] ?? [])));
            $summary_parts[] = $labels[$pid] . ': OK (' . $count . ' model)';
            if (!empty($res['reply'])) {
                $replies[] = $labels[$pid] . ' -> ' . trim((string) $res['reply']);
            }
        }

        $summary = implode(' | ', $summary_parts);

        if ($ok_count === 0) {
            return new WP_Error('hybrid_test_failed', 'Kedua provider gagal dihubungi. ' . $summary);
        }

        return [
            'provider' => 'Kombinasi Gemini + 9Router (Auto-Failover)',
            'models'   => [],
            'models_by_provider' => $models_by_provider,
            'reply'    => implode(' | ', $replies),
            'count'    => $total_models,
            'summary'  => $summary,
        ];
    }
}
