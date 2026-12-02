<?php
define('ESTOQUE_SETUP_MODE', true);

require_once __DIR__ . '/includes/funcoes.php';
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    require_once __DIR__ . '/src/Services/SetupInstaller.php';
}

use Estoque\Services\SetupInstaller;

$lockFile = __DIR__ . '/config/installed.lock';
$isLocked = file_exists($lockFile);

if ($isLocked) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test_connection') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'O sistema já está instalado.']);
        exit;
    }
    http_response_code(403);
}

$form = [
    'db_host' => defined('DB_HOST') ? DB_HOST : 'localhost',
    'db_name' => defined('DB_NAME') ? DB_NAME : 'estoque_db',
    'db_user' => defined('DB_USER') ? DB_USER : 'root',
    'admin_name' => '',
    'admin_email' => '',
];

$error = '';
$installSuccess = false;
$warnings = [];

if (!$isLocked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'install';

    if ($action === 'test_connection') {
        header('Content-Type: application/json; charset=utf-8');
        if (!verificarCsrfToken()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'message' => 'Token de segurança inválido. Recarregue a página.']);
            exit;
        }

        $host = trim((string) ($_POST['db_host'] ?? ''));
        $dbname = trim((string) ($_POST['db_name'] ?? ''));
        $user = trim((string) ($_POST['db_user'] ?? ''));
        $pass = (string) ($_POST['db_pass'] ?? '');

        try {
            $result = SetupInstaller::testConnection($host, $user, $pass, $dbname);
            echo json_encode($result);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if (!verificarCsrfToken()) {
        $error = 'Sessão expirada ou token de segurança inválido. Recarregue a página e tente novamente.';
    } else {
        $form['db_host'] = trim((string) ($_POST['db_host'] ?? ''));
        $form['db_name'] = trim((string) ($_POST['db_name'] ?? ''));
        $form['db_user'] = trim((string) ($_POST['db_user'] ?? ''));
        $dbPass = (string) ($_POST['db_pass'] ?? '');
        $form['admin_name'] = trim((string) ($_POST['admin_name'] ?? ''));
        $form['admin_email'] = trim((string) ($_POST['admin_email'] ?? ''));
        $adminPass = (string) ($_POST['admin_pass'] ?? '');

        try {
            $result = SetupInstaller::install(
                $form['db_host'],
                $form['db_user'],
                $dbPass,
                $form['db_name'],
                $form['admin_name'],
                $form['admin_email'],
                $adminPass,
                __DIR__
            );
            $installSuccess = true;
            $warnings = $result['warnings'] ?? [];
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Instalação Inicial - Estoque Pro</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link href="<?php echo htmlspecialchars(url('/assets/css/style.css'), ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo @filemtime(__DIR__ . '/assets/css/style.css') ?: '2.1'; ?>" rel="stylesheet">
    <style>
        body {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            background-color: var(--slate-900, #0f172a);
            font-family: var(--font-sans, 'Inter', sans-serif);
            padding: 1.5rem;
        }
        .setup-card {
            width: 100%;
            max-width: 540px;
            padding: 2.25rem;
            background: #ffffff;
            border: 1px solid var(--slate-800, #1e293b);
            border-radius: var(--border-radius-lg, 0.75rem);
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.3), 0 8px 10px -6px rgba(0, 0, 0, 0.3);
        }
        .setup-fieldset {
            border: 1px solid #e2e8f0;
            border-radius: 0.5rem;
            padding: 1.25rem;
            margin-bottom: 1.25rem;
        }
        .setup-fieldset legend {
            float: none;
            width: auto;
            padding: 0 0.5rem;
            font-size: 0.95rem;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 0.75rem;
        }
        .field-group {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
            margin-bottom: 1rem;
        }
        .field-group:last-child {
            margin-bottom: 0;
        }
        .field-group label {
            font-weight: 500;
            color: #1e293b;
            font-size: 0.9rem;
        }
        .field-hint {
            font-size: 0.82rem;
            color: #475569;
        }
        .setup-input {
            font: inherit;
            font-size: max(1rem, 1em);
            min-height: 48px;
            border: 1px solid #64748b;
            border-radius: 0.375rem;
            padding: 0.625rem 0.75rem;
            width: 100%;
            box-sizing: border-box;
        }
        .setup-input:focus-visible {
            outline: 3px solid #0b57d0;
            outline-offset: 2px;
            border-color: #0b57d0;
        }
        .setup-input:user-invalid {
            border-color: #dc2626;
        }
        .error-msg {
            display: none;
            color: #b91c1c;
            font-size: 0.85rem;
            margin-top: 0.25rem;
        }
        .setup-input:user-invalid ~ .error-msg {
            display: block;
        }
        .btn-touch {
            min-height: 48px;
        }
    </style>
</head>
<body>
    <main class="setup-card">
        <div class="text-center mb-4">
            <div class="mb-3 d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 56px; height: 56px; background-color: var(--primary-subtle, #dbeafe); color: var(--primary, #2563eb);">
                <i class="bi bi-database-gear fs-2" aria-hidden="true"></i>
            </div>
            <h1 class="h4 mb-1 fw-bold text-dark">Configuração Inicial</h1>
            <p class="text-muted small mb-0">Estoque Pro &mdash; Banco de Dados e Administrador</p>
        </div>

        <?php if ($isLocked): ?>
            <div class="alert alert-warning" role="alert">
                <strong><i class="bi bi-lock-fill me-1" aria-hidden="true"></i>Sistema já instalado.</strong><br>
                O assistente de instalação foi bloqueado por segurança. Para reconfigurar o banco de dados, remova manualmente o arquivo <code>config/installed.lock</code> no servidor.
            </div>
            <a href="<?php echo htmlspecialchars(url('/login.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary w-100 btn-touch d-inline-flex align-items-center justify-content-center">
                Ir para o Login
            </a>
        <?php elseif ($installSuccess): ?>
            <div class="alert alert-success" role="status">
                <strong><i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>Instalação concluída!</strong><br>
                O banco de dados <code><?php echo htmlspecialchars($form['db_name'], ENT_QUOTES, 'UTF-8'); ?></code> foi configurado, as tabelas e migrações foram aplicadas e o usuário administrador foi criado.
            </div>
            <?php if (!empty($warnings)): ?>
                <div class="alert alert-info small" role="status">
                    <strong>Avisos não críticos:</strong>
                    <ul class="mb-0 mt-1">
                        <?php foreach ($warnings as $warning): ?>
                            <li><?php echo htmlspecialchars($warning, ENT_QUOTES, 'UTF-8'); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <a href="<?php echo htmlspecialchars(url('/login.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary w-100 btn-touch d-inline-flex align-items-center justify-content-center">
                Acessar o Sistema
            </a>
        <?php else: ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>
                    <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div id="live-status" class="visually-hidden" aria-live="polite"></div>

            <form id="setup-form" method="POST" action="" novalidate>
                <?php echo campoCsrf(); ?>
                <input type="hidden" name="action" value="install">

                <fieldset class="setup-fieldset">
                    <legend>Conexão com o Banco de Dados (MySQL)</legend>

                    <div class="field-group">
                        <label for="db_host">Local (Host) <span aria-hidden="true" class="text-danger">*</span></label>
                        <span id="db_host-hint" class="field-hint">Ex.: localhost, 127.0.0.1 ou nome do serviço no Docker (porta padrão 3306).</span>
                        <input
                            type="text"
                            id="db_host"
                            name="db_host"
                            class="setup-input"
                            value="<?php echo htmlspecialchars($form['db_host'], ENT_QUOTES, 'UTF-8'); ?>"
                            required
                            autocorrect="off"
                            autocapitalize="none"
                            spellcheck="false"
                            enterkeyhint="next"
                            aria-invalid="false"
                            aria-describedby="db_host-hint"
                            data-error="db_host-error"
                        >
                        <span id="db_host-error" class="error-msg"><span role="img" aria-label="Erro">❌</span> Informe o endereço do servidor MySQL.</span>
                    </div>

                    <div class="field-group">
                        <label for="db_name">Banco de Dados <span aria-hidden="true" class="text-danger">*</span></label>
                        <span id="db_name-hint" class="field-hint">Apenas letras, números e sublinhado (_). Será criado se ainda não existir.</span>
                        <input
                            type="text"
                            id="db_name"
                            name="db_name"
                            class="setup-input"
                            value="<?php echo htmlspecialchars($form['db_name'], ENT_QUOTES, 'UTF-8'); ?>"
                            required
                            pattern="[a-zA-Z0-9_]+"
                            autocorrect="off"
                            autocapitalize="none"
                            spellcheck="false"
                            enterkeyhint="next"
                            aria-invalid="false"
                            aria-describedby="db_name-hint"
                            data-error="db_name-error"
                        >
                        <span id="db_name-error" class="error-msg"><span role="img" aria-label="Erro">❌</span> Use apenas letras, números e sublinhado (_).</span>
                    </div>

                    <div class="field-group">
                        <label for="db_user">Usuário <span aria-hidden="true" class="text-danger">*</span></label>
                        <input
                            type="text"
                            id="db_user"
                            name="db_user"
                            class="setup-input"
                            value="<?php echo htmlspecialchars($form['db_user'], ENT_QUOTES, 'UTF-8'); ?>"
                            required
                            autocomplete="username"
                            autocorrect="off"
                            autocapitalize="none"
                            spellcheck="false"
                            enterkeyhint="next"
                            aria-invalid="false"
                            data-error="db_user-error"
                        >
                        <span id="db_user-error" class="error-msg"><span role="img" aria-label="Erro">❌</span> Informe o usuário do banco de dados.</span>
                    </div>

                    <div class="field-group">
                        <label for="db_pass">Senha do Banco</label>
                        <span id="db_pass-hint" class="field-hint">Deixe em branco caso o servidor local não exija senha.</span>
                        <input
                            type="password"
                            id="db_pass"
                            name="db_pass"
                            class="setup-input"
                            autocomplete="new-password"
                            enterkeyhint="next"
                            aria-invalid="false"
                            aria-describedby="db_pass-hint"
                        >
                    </div>

                    <div class="mt-3">
                        <button type="button" id="btn-test-db" class="btn btn-outline-secondary btn-touch w-100">
                            <i class="bi bi-plug me-1" aria-hidden="true"></i>Testar Conexão
                        </button>
                        <div id="test-db-result" class="mt-2 small" role="status" aria-live="polite"></div>
                    </div>
                </fieldset>

                <fieldset class="setup-fieldset">
                    <legend>Primeiro Administrador</legend>

                    <div class="field-group">
                        <label for="admin_name">Nome <span aria-hidden="true" class="text-danger">*</span></label>
                        <input
                            type="text"
                            id="admin_name"
                            name="admin_name"
                            class="setup-input"
                            value="<?php echo htmlspecialchars($form['admin_name'], ENT_QUOTES, 'UTF-8'); ?>"
                            required
                            autocomplete="name"
                            enterkeyhint="next"
                            aria-invalid="false"
                            data-error="admin_name-error"
                        >
                        <span id="admin_name-error" class="error-msg"><span role="img" aria-label="Erro">❌</span> Informe o nome do administrador.</span>
                    </div>

                    <div class="field-group">
                        <label for="admin_email">E-mail <span aria-hidden="true" class="text-danger">*</span></label>
                        <input
                            type="email"
                            id="admin_email"
                            name="admin_email"
                            class="setup-input"
                            value="<?php echo htmlspecialchars($form['admin_email'], ENT_QUOTES, 'UTF-8'); ?>"
                            required
                            autocomplete="email"
                            autocorrect="off"
                            autocapitalize="none"
                            spellcheck="false"
                            enterkeyhint="next"
                            aria-invalid="false"
                            data-error="admin_email-error"
                        >
                        <span id="admin_email-error" class="error-msg"><span role="img" aria-label="Erro">❌</span> Informe um e-mail válido (ex.: admin@empresa.com).</span>
                    </div>

                    <div class="field-group">
                        <label for="admin_pass">Senha <span aria-hidden="true" class="text-danger">*</span></label>
                        <span id="admin_pass-hint" class="field-hint">Mínimo de 6 caracteres.</span>
                        <input
                            type="password"
                            id="admin_pass"
                            name="admin_pass"
                            class="setup-input"
                            required
                            minlength="6"
                            autocomplete="new-password"
                            enterkeyhint="done"
                            aria-invalid="false"
                            aria-describedby="admin_pass-hint"
                            data-error="admin_pass-error"
                        >
                        <span id="admin_pass-error" class="error-msg"><span role="img" aria-label="Erro">❌</span> A senha deve ter pelo menos 6 caracteres.</span>
                    </div>
                </fieldset>

                <button type="submit" id="btn-install" class="btn btn-primary btn-lg w-100 btn-touch">
                    Instalar e Configurar Sistema
                </button>
            </form>
        <?php endif; ?>
    </main>

    <script>
    (function () {
        const form = document.getElementById('setup-form');
        if (!form) return;

        const liveRegion = document.getElementById('live-status');
        const btnTest = document.getElementById('btn-test-db');
        const testResult = document.getElementById('test-db-result');
        const btnInstall = document.getElementById('btn-install');

        function syncFieldAria(field) {
            const errorId = field.dataset.error;
            const isInvalid = field.matches(':user-invalid') || (field.dataset.submitted === 'true' && !field.checkValidity());
            field.setAttribute('aria-invalid', isInvalid ? 'true' : 'false');

            if (errorId) {
                const current = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
                const withoutError = current.filter(id => id !== errorId);
                if (isInvalid) {
                    withoutError.push(errorId);
                }
                if (withoutError.length > 0) {
                    field.setAttribute('aria-describedby', withoutError.join(' '));
                } else {
                    field.removeAttribute('aria-describedby');
                }
            }
            return isInvalid;
        }

        const fields = Array.from(form.querySelectorAll('.setup-input'));
        fields.forEach(field => {
            field.addEventListener('blur', () => {
                if (syncFieldAria(field) && liveRegion) {
                    const errEl = document.getElementById(field.dataset.error);
                    if (errEl) liveRegion.textContent = errEl.textContent;
                }
            });
            field.addEventListener('input', () => {
                if (field.checkValidity()) {
                    field.dataset.submitted = 'false';
                }
                syncFieldAria(field);
            });
        });

        form.addEventListener('submit', (e) => {
            let firstInvalid = null;
            fields.forEach(field => {
                field.dataset.submitted = 'true';
                if (!field.checkValidity()) {
                    field.setAttribute('aria-invalid', 'true');
                    if (field.dataset.error) {
                        const errEl = document.getElementById(field.dataset.error);
                        if (errEl) errEl.style.display = 'block';
                    }
                    syncFieldAria(field);
                    if (!firstInvalid) firstInvalid = field;
                }
            });

            if (firstInvalid) {
                e.preventDefault();
                firstInvalid.focus();
                return;
            }

            btnInstall.disabled = true;
            btnInstall.textContent = 'Instalando banco de dados...';
        });

        btnTest.addEventListener('click', async () => {
            testResult.className = 'mt-2 small text-muted';
            testResult.textContent = 'Testando conexão com o MySQL...';
            btnTest.disabled = true;

            try {
                const payload = new FormData();
                payload.append('csrf_token', form.querySelector('input[name="csrf_token"]').value);
                payload.append('action', 'test_connection');
                payload.append('db_host', document.getElementById('db_host').value);
                payload.append('db_name', document.getElementById('db_name').value);
                payload.append('db_user', document.getElementById('db_user').value);
                payload.append('db_pass', document.getElementById('db_pass').value);

                const res = await fetch('', { method: 'POST', body: payload });
                const data = await res.json();

                if (data.ok) {
                    testResult.className = 'mt-2 small text-success fw-medium';
                    testResult.textContent = '✅ ' + data.message;
                } else {
                    testResult.className = 'mt-2 small text-danger fw-medium';
                    testResult.textContent = '❌ ' + (data.message || 'Não foi possível conectar.');
                }
            } catch (err) {
                testResult.className = 'mt-2 small text-danger fw-medium';
                testResult.textContent = '❌ Erro de comunicação ao testar conexão.';
            } finally {
                btnTest.disabled = false;
            }
        });
    })();
    </script>
</body>
</html>
