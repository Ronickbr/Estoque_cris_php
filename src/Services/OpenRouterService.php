<?php

namespace Estoque\Services;

use PDO;
use PDOException;
use InvalidArgumentException;
use RuntimeException;

class OpenRouterService
{
    public const DEFAULT_MODEL = 'meta-llama/llama-3.3-70b-instruct:free';
    public const API_URL = 'https://openrouter.ai/api/v1/chat/completions';

    public const FREE_MODELS = [
        'meta-llama/llama-3.3-70b-instruct:free' => 'Meta Llama 3.3 70B Instruct (Gratuito)',
        'google/gemma-3-27b-it:free' => 'Google Gemma 3 27B (Gratuito)',
        'deepseek/deepseek-r1-0528:free' => 'DeepSeek R1 0528 (Gratuito)',
        'qwen/qwen3-235b-a22b:free' => 'Qwen 3 235B (Gratuito)',
        'mistralai/mistral-small-3.1-24b-instruct:free' => 'Mistral Small 3.1 24B (Gratuito)',
    ];

    private $conn;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    /**
     * Retorna configurações públicas da integração OpenRouter (nunca expõe a chave completa).
     */
    public function getAiConfig(): array
    {
        $rows = $this->readSettingsRows();
        $apiKey = $this->resolveApiKey($rows);
        $model = trim((string)($rows['openrouter_model'] ?? ''));
        if ($model === '') {
            $model = self::DEFAULT_MODEL;
        }
        $enabled = !isset($rows['openrouter_enabled']) || $rows['openrouter_enabled'] !== '0';

        return [
            'enabled' => $enabled,
            'model' => $model,
            'has_api_key' => $apiKey !== '',
            'api_key_masked' => $this->maskApiKey($apiKey),
            'available_free_models' => self::FREE_MODELS,
        ];
    }

    /**
     * Salva configurações da IA OpenRouter na tabela replenishment_settings.
     */
    public function saveAiConfig(array $input): array
    {
        $this->ensureSettingsTable();

        $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "
                INSERT INTO replenishment_settings (setting_key, setting_value, updated_at)
                VALUES (?, ?, NOW())
                ON CONFLICT(setting_key) DO UPDATE SET
                    setting_value = excluded.setting_value,
                    updated_at = NOW()
            "
            : "
                INSERT INTO replenishment_settings (setting_key, setting_value, updated_at)
                VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value),
                    updated_at = NOW()
            ";
        $stmt = $this->conn->prepare($sql);

        if (array_key_exists('openrouter_enabled', $input)) {
            $enabledVal = ($input['openrouter_enabled'] === true || $input['openrouter_enabled'] === '1' || $input['openrouter_enabled'] === 1 || $input['openrouter_enabled'] === 'on') ? '1' : '0';
            $stmt->execute(['openrouter_enabled', $enabledVal]);
        }

        if (array_key_exists('openrouter_model', $input)) {
            $model = trim((string)$input['openrouter_model']);
            if ($model === '') {
                $model = self::DEFAULT_MODEL;
            }
            if (strlen($model) > 180) {
                throw new InvalidArgumentException('Nome do modelo OpenRouter muito longo.');
            }
            $stmt->execute(['openrouter_model', $model]);
        }

        if (!empty($input['clear_openrouter_api_key'])) {
            $stmt->execute(['openrouter_api_key', '']);
        } elseif (isset($input['openrouter_api_key'])) {
            $newKey = trim((string)$input['openrouter_api_key']);
            if ($newKey !== '') {
                if (strlen($newKey) > 255) {
                    throw new InvalidArgumentException('Chave API OpenRouter inválida.');
                }
                $stmt->execute(['openrouter_api_key', $newKey]);
            }
        }

        return $this->getAiConfig();
    }

    /**
     * Gera insights de reposição usando a API OpenRouter com base nos dados calculados.
     * Nunca cria pedidos automaticamente.
     *
     * @param array $analysis Resultado de ReplenishmentService::analyzeAll()
     * @param callable|null $httpClient Opcional para testes: fn(string $url, array $headers, string $body): array{status:int, body:string}
     */
    public function generateReplenishmentInsights(array $analysis, ?callable $httpClient = null): array
    {
        $rows = $this->readSettingsRows();
        $enabled = !isset($rows['openrouter_enabled']) || $rows['openrouter_enabled'] !== '0';
        if (!$enabled) {
            throw new InvalidArgumentException('A análise por IA está desativada nas configurações.');
        }

        $apiKey = $this->resolveApiKey($rows);
        if ($apiKey === '') {
            throw new InvalidArgumentException('Configure sua chave gratuita da API OpenRouter em "Configurar Prazos e Margem" (ou defina OPENROUTER_API_KEY no servidor).');
        }

        $model = trim((string)($rows['openrouter_model'] ?? ''));
        if ($model === '') {
            $model = self::DEFAULT_MODEL;
        }

        $promptPayload = $this->buildCompactPromptData($analysis);
        $systemPrompt = implode("\n", [
            'Você é um assistente especialista em gestão de estoque para uma loja de suplementos alimentares.',
            'Sua função principal é verificar se cada produto REALMENTE está tendo saída/vendas consistentes para decidir se deve ou não gerar notificação de novo pedido.',
            'Regras obrigatórias:',
            '1. Use APENAS os números fornecidos nos dados; nunca invente vendas, estoques ou prazos.',
            '2. Nunca sugira enviar pedidos automaticamente; deixe claro que é apenas uma recomendação de apoio à decisão.',
            '3. Se um produto NÃO tem vendas reais ou tem saída esporádica/insuficiente, marque "deve_pedir": false para não gerar notificação de pedido.',
            '4. Responda EXCLUSIVAMENTE em JSON válido com as chaves:',
            '   - "resumo": string (visão geral em 2 a 3 frases em português do Brasil)',
            '   - "prioridades": array de strings (até 5 ações práticas priorizadas, citando produto e quantidade sugerida quando houver)',
            '   - "alertas": array de strings (até 4 observações sobre produtos sem saída real, dados insuficientes ou histórico legado)',
            '   - "decisoes_produtos": array de objetos {"product_id": string, "deve_pedir": boolean, "motivo": string} avaliando os itens candidatos enviados',
        ]);

        $userPrompt = "Dados atuais de reposição da loja de suplementos:\n" . json_encode($promptPayload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $requestBody = json_encode([
            'model' => $model,
            'temperature' => 0.2,
            'max_tokens' => 700,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
            'HTTP-Referer: http://localhost',
            'X-Title: Estoque Suplementos - Reposicao',
        ];

        $response = $httpClient !== null
            ? $httpClient(self::API_URL, $headers, $requestBody)
            : $this->performHttpPost(self::API_URL, $headers, $requestBody);

        $statusCode = (int)($response['status'] ?? 0);
        $rawResponse = (string)($response['body'] ?? '');
        $decoded = json_decode($rawResponse, true);

        if ($statusCode === 401 || $statusCode === 403) {
            throw new RuntimeException('Chave da API OpenRouter inválida ou sem permissão (HTTP ' . $statusCode . ').');
        }
        if ($statusCode === 429) {
            throw new RuntimeException('Limite de requisições do modelo gratuito OpenRouter atingido. Aguarde alguns instantes ou troque o modelo gratuito.');
        }
        if ($statusCode < 200 || $statusCode >= 300) {
            $errMsg = $decoded['error']['message'] ?? ('Falha ao consultar OpenRouter (HTTP ' . $statusCode . ').');
            throw new RuntimeException($errMsg);
        }

        $content = trim((string)($decoded['choices'][0]['message']['content'] ?? ''));
        if ($content === '') {
            throw new RuntimeException('O modelo OpenRouter retornou uma resposta vazia.');
        }

        $parsed = $this->parseAiContent($content);

        return [
            'model' => $decoded['model'] ?? $model,
            'resumo' => $parsed['resumo'],
            'prioridades' => $parsed['prioridades'],
            'alertas' => $parsed['alertas'],
            'decisoes_produtos' => $parsed['decisoes_produtos'],
            'raw_text' => $content,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    private function buildCompactPromptData(array $analysis): array
    {
        $recommendations = $analysis['recommendations'] ?? [];
        $urgent = array_values(array_filter($recommendations, static fn($r) => ($r['status'] ?? '') === 'comprar_agora'));
        $insufficient = array_values(array_filter($recommendations, static fn($r) => ($r['status'] ?? '') === 'dados_insuficientes'));
        $canWait = array_values(array_filter($recommendations, static fn($r) => ($r['status'] ?? '') === 'pode_esperar'));

        $mapItem = static function (array $r): array {
            return [
                'product_id' => $r['product_id'] ?? '',
                'produto' => $r['product_name'] ?? '',
                'fabricante' => $r['manufacturer_name'] ?? '',
                'estoque' => $r['stock'] ?? 0,
                'estoque_minimo' => $r['min_stock'] ?? 0,
                'vendido_30d' => $r['sold_30d'] ?? 0,
                'vendido_90d' => $r['sold_90d'] ?? 0,
                'eventos_venda_90d' => $r['sales_events_90d'] ?? 0,
                'media_diaria' => $r['effective_daily_avg'] ?? 0,
                'dias_duracao' => $r['days_remaining'] ?? null,
                'qtd_sugerida' => $r['suggested_qty'] ?? null,
                'historico_legado' => !empty($r['has_legacy_history']),
            ];
        };

        return [
            'parametros' => $analysis['settings'] ?? [],
            'resumo_quantidades' => $analysis['summary'] ?? [],
            'mais_vendidos_30d' => array_slice($analysis['top_sellers_30d'] ?? [], 0, 5),
            'fazer_pedido_agora' => array_map($mapItem, array_slice($urgent, 0, 12)),
            'dados_insuficientes' => array_map($mapItem, array_slice($insufficient, 0, 8)),
            'pode_esperar_amostra' => array_map($mapItem, array_slice($canWait, 0, 5)),
        ];
    }

    private function parseAiContent(string $content): array
    {
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/mi', '', trim($content));
        $json = json_decode((string)$clean, true);

        if (is_array($json) && isset($json['resumo'])) {
            $decisions = [];
            if (is_array($json['decisoes_produtos'] ?? null)) {
                foreach ($json['decisoes_produtos'] as $d) {
                    if (is_array($d) && !empty($d['product_id'])) {
                        $decisions[] = [
                            'product_id' => (string)$d['product_id'],
                            'deve_pedir' => !empty($d['deve_pedir']),
                            'motivo' => trim((string)($d['motivo'] ?? '')),
                        ];
                    }
                }
            }

            return [
                'resumo' => trim((string)$json['resumo']),
                'prioridades' => is_array($json['prioridades'] ?? null)
                    ? array_values(array_map('strval', $json['prioridades']))
                    : [],
                'alertas' => is_array($json['alertas'] ?? null)
                    ? array_values(array_map('strval', $json['alertas']))
                    : [],
                'decisoes_produtos' => $decisions,
            ];
        }

        return [
            'resumo' => trim($content),
            'prioridades' => [],
            'alertas' => [],
            'decisoes_produtos' => [],
        ];
    }

    private function performHttpPost(string $url, array $headers, string $body): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_CONNECTTIMEOUT => 10,
            ]);
            $responseBody = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($responseBody === false) {
                throw new RuntimeException('Erro de conexão com OpenRouter: ' . ($curlErr ?: 'falha desconhecida'));
            }

            return ['status' => $httpCode, 'body' => (string)$responseBody];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => 25,
                'ignore_errors' => true,
            ],
        ]);
        $responseBody = @file_get_contents($url, false, $context);
        if ($responseBody === false) {
            throw new RuntimeException('Não foi possível conectar à API OpenRouter.');
        }

        $httpCode = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $httpCode = (int)$m[1];
        }

        return ['status' => $httpCode, 'body' => (string)$responseBody];
    }

    private function readSettingsRows(): array
    {
        try {
            $stmt = $this->conn->query("SELECT setting_key, setting_value FROM replenishment_settings");
            return $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        } catch (PDOException $e) {
            return [];
        }
    }

    private function resolveApiKey(array $rows): string
    {
        $dbKey = trim((string)($rows['openrouter_api_key'] ?? ''));
        if ($dbKey !== '') {
            return $dbKey;
        }
        $envKey = getenv('OPENROUTER_API_KEY');
        return is_string($envKey) ? trim($envKey) : '';
    }

    private function maskApiKey(string $apiKey): string
    {
        $len = strlen($apiKey);
        if ($len === 0) {
            return '';
        }
        if ($len <= 10) {
            return str_repeat('*', $len);
        }
        return substr($apiKey, 0, 6) . '...' . substr($apiKey, -4);
    }

    private function ensureSettingsTable(): void
    {
        $this->conn->exec("
            CREATE TABLE IF NOT EXISTS replenishment_settings (
                setting_key VARCHAR(64) NOT NULL,
                setting_value VARCHAR(255) NOT NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (setting_key)
            )
        ");
    }
}
