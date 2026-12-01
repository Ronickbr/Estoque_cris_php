<?php
require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../config/database.php';

if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
} else {
    require_once __DIR__ . '/../../src/Services/ReplenishmentService.php';
    require_once __DIR__ . '/../../src/Services/NotificationService.php';
    require_once __DIR__ . '/../../src/Services/OpenRouterService.php';
}

use Estoque\Services\ReplenishmentService;
use Estoque\Services\NotificationService;
use Estoque\Services\OpenRouterService;

verificarLogin();

header('Content-Type: application/json; charset=utf-8');

try {
    $replenishmentService = new ReplenishmentService($conn);
    $notificationService = new NotificationService($conn);
    $openRouterService = new OpenRouterService($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $rawBody = file_get_contents('php://input');
        $jsonInput = json_decode($rawBody, true);

        if (is_array($jsonInput) && isset($jsonInput['csrf_token']) && empty($_POST['csrf_token'])) {
            $_POST['csrf_token'] = $jsonInput['csrf_token'];
        }

        exigirCsrf('/index.php');

        $input = is_array($jsonInput) ? array_merge($_POST, $jsonInput) : $_POST;
        $action = $input['action'] ?? 'save_settings';

        if ($action === 'analyze_ai') {
            $analysis = $replenishmentService->analyzeAll();
            $aiAnalysis = $openRouterService->generateReplenishmentInsights($analysis);
            $notificationService->syncReplenishmentNotifications(
                $replenishmentService,
                $aiAnalysis['decisoes_produtos'] ?? []
            );

            echo json_encode([
                'status' => 'success',
                'data' => [
                    'ai_analysis' => $aiAnalysis,
                    'ai_config' => $openRouterService->getAiConfig(),
                    'unread' => (int)$notificationService->countUnread(),
                ],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $replenishmentService->saveSettings($input);
        $openRouterService->saveAiConfig($input);
        $analysis = $notificationService->syncReplenishmentNotifications($replenishmentService);
        $analysis['ai_config'] = $openRouterService->getAiConfig();

        echo json_encode([
            'status' => 'success',
            'data' => $analysis,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $analysis = $notificationService->syncReplenishmentNotifications($replenishmentService);
        $analysis['ai_config'] = $openRouterService->getAiConfig();

        echo json_encode([
            'status' => 'success',
            'data' => $analysis,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(405);
    echo json_encode([
        'status' => 'error',
        'message' => 'Método não permitido.',
    ], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
