// Scripts personalizados para o Gerenciador de Estoque

document.addEventListener('DOMContentLoaded', function() {
    // 1. Inicializar tooltips do Bootstrap
    const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.forEach(function (tooltipTriggerEl) {
        new bootstrap.Tooltip(tooltipTriggerEl);
    });
    
    // 2. Destacar status de estoque visualmente
    const itensEstoque = document.querySelectorAll('.status-estoque');
    if (itensEstoque.length > 0) {
        itensEstoque.forEach(item => {
            const valorEstoque = parseInt(item.textContent, 10);
            if (!isNaN(valorEstoque)) {
                if (valorEstoque < 5) {
                    item.classList.add('estoque-baixo');
                } else if (valorEstoque <= 20) {
                    item.classList.add('estoque-medio');
                } else {
                    item.classList.add('estoque-alto');
                }
            }
        });
    }
    
    // 3. Máscara para inputs numéricos
    const inputsNumericos = document.querySelectorAll('.apenas-numeros');
    if (inputsNumericos.length > 0) {
        inputsNumericos.forEach(input => {
            input.addEventListener('input', function() {
                this.value = this.value.replace(/[^0-9]/g, '');
            });
        });
    }

    // 4. Manipulador Global do Modal de Exclusão (POST + CSRF)
    const confirmDeleteModalEl = document.getElementById('confirmDeleteModal');
    if (confirmDeleteModalEl) {
        confirmDeleteModalEl.addEventListener('show.bs.modal', function(event) {
            const button = event.relatedTarget;
            if (!button) return;

            const form = document.getElementById('confirmDeleteForm');
            const itemSpan = document.getElementById('itemToDelete');
            const idInput = document.getElementById('confirmDeleteId');
            const arquivoInput = document.getElementById('confirmDeleteArquivo');

            // Extrair dados do botão acionador
            const itemName = button.getAttribute('data-name') || button.getAttribute('data-item-name') || 'este item';
            let actionUrl = button.getAttribute('data-action') || button.getAttribute('href') || '';
            let id = button.getAttribute('data-id') || '';
            let arquivo = button.getAttribute('data-arquivo') || '';

            // Se o href possui parâmetros de query, extraí-los caso id/arquivo estejam vazios
            if (actionUrl && actionUrl.includes('?')) {
                const parts = actionUrl.split('?');
                const baseUrl = parts[0];
                const queryParams = new URLSearchParams(parts[1]);

                if (!id && queryParams.has('id')) {
                    id = queryParams.get('id');
                }
                if (!arquivo && queryParams.has('arquivo')) {
                    arquivo = queryParams.get('arquivo');
                }
                // Definir action para a rota POST sem query strings
                actionUrl = baseUrl;
            }

            if (itemSpan) itemSpan.textContent = itemName;
            if (form && actionUrl) form.action = actionUrl;
            if (idInput) idInput.value = id;
            if (arquivoInput) arquivoInput.value = arquivo;
        });
    }

    // Interceptar cliques em botões com [data-delete] ou .excluir-btn que não tenham data-bs-toggle
    document.querySelectorAll('[data-delete], .excluir-btn').forEach(button => {
        if (!button.hasAttribute('data-bs-toggle')) {
            button.addEventListener('click', function(e) {
                e.preventDefault();
                const form = document.getElementById('confirmDeleteForm');
                const itemSpan = document.getElementById('itemToDelete');
                const idInput = document.getElementById('confirmDeleteId');
                const arquivoInput = document.getElementById('confirmDeleteArquivo');

                const itemName = this.getAttribute('data-name') || this.getAttribute('data-item-name') || 'este item';
                let actionUrl = this.getAttribute('data-action') || this.getAttribute('href') || '';
                let id = this.getAttribute('data-id') || '';
                let arquivo = this.getAttribute('data-arquivo') || '';

                if (actionUrl && actionUrl.includes('?')) {
                    const parts = actionUrl.split('?');
                    const baseUrl = parts[0];
                    const queryParams = new URLSearchParams(parts[1]);
                    if (!id && queryParams.has('id')) id = queryParams.get('id');
                    if (!arquivo && queryParams.has('arquivo')) arquivo = queryParams.get('arquivo');
                    actionUrl = baseUrl;
                }

                if (itemSpan) itemSpan.textContent = itemName;
                if (form && actionUrl) form.action = actionUrl;
                if (idInput) idInput.value = id;
                if (arquivoInput) arquivoInput.value = arquivo;

                if (confirmDeleteModalEl) {
                    const modal = bootstrap.Modal.getInstance(confirmDeleteModalEl) || new bootstrap.Modal(confirmDeleteModalEl);
                    modal.show();
                }
            });
        }
    });

    // 5. Manipulador Global do Modal de Restauração de Backup (POST + CSRF)
    const confirmRestoreModalEl = document.getElementById('confirmRestoreModal');
    if (confirmRestoreModalEl) {
        confirmRestoreModalEl.addEventListener('show.bs.modal', function(event) {
            const button = event.relatedTarget;
            if (!button) return;

            const form = document.getElementById('confirmRestoreForm');
            const itemSpan = document.getElementById('itemToRestore');
            const arquivoInput = document.getElementById('confirmRestoreArquivo');

            const itemName = button.getAttribute('data-name') || button.getAttribute('data-item-name') || button.getAttribute('data-arquivo') || 'este backup';
            let actionUrl = button.getAttribute('data-action') || button.getAttribute('href') || '';
            let arquivo = button.getAttribute('data-arquivo') || '';

            if (actionUrl && actionUrl.includes('?')) {
                const parts = actionUrl.split('?');
                const baseUrl = parts[0];
                const queryParams = new URLSearchParams(parts[1]);
                if (!arquivo && queryParams.has('arquivo')) arquivo = queryParams.get('arquivo');
                actionUrl = baseUrl;
            }

            if (itemSpan) itemSpan.textContent = itemName;
            if (form && actionUrl) form.action = actionUrl;
            if (arquivoInput) arquivoInput.value = arquivo;
        });
    }

    // Interceptar cliques em botões .restaurar-btn que não tenham data-bs-toggle
    document.querySelectorAll('.restaurar-btn').forEach(button => {
        if (!button.hasAttribute('data-bs-toggle')) {
            button.addEventListener('click', function(e) {
                e.preventDefault();
                const form = document.getElementById('confirmRestoreForm');
                const itemSpan = document.getElementById('itemToRestore');
                const arquivoInput = document.getElementById('confirmRestoreArquivo');

                const itemName = this.getAttribute('data-name') || this.getAttribute('data-item-name') || this.getAttribute('data-arquivo') || 'este backup';
                let actionUrl = this.getAttribute('data-action') || this.getAttribute('href') || '';
                let arquivo = this.getAttribute('data-arquivo') || '';

                if (actionUrl && actionUrl.includes('?')) {
                    const parts = actionUrl.split('?');
                    const baseUrl = parts[0];
                    const queryParams = new URLSearchParams(parts[1]);
                    if (!arquivo && queryParams.has('arquivo')) arquivo = queryParams.get('arquivo');
                    actionUrl = baseUrl;
                }

                if (itemSpan) itemSpan.textContent = itemName;
                if (form && actionUrl) form.action = actionUrl;
                if (arquivoInput) arquivoInput.value = arquivo;

                if (confirmRestoreModalEl) {
                    const modal = bootstrap.Modal.getInstance(confirmRestoreModalEl) || new bootstrap.Modal(confirmRestoreModalEl);
                    modal.show();
                }
            });
        }
    });

    // 6. Auto-fechamento suave de alertas de sucesso (5 segundos)
    document.querySelectorAll('.alert.alert-success:not(.no-auto-dismiss)').forEach(alertEl => {
        setTimeout(() => {
            if (document.body.contains(alertEl)) {
                const bsAlert = bootstrap.Alert.getInstance(alertEl) || new bootstrap.Alert(alertEl);
                if (bsAlert) {
                    bsAlert.close();
                }
            }
        }, 5000);
    });
});

// Funções globais de interface
function getAppUrl(path) {
    let base = window.APP_BASE_URL;
    if (base === undefined || base === null) {
        base = window.location.pathname.startsWith('/estoque') ? '/estoque' : '';
    }
    const cleanPath = '/' + (path || '').replace(/^\/+/, '');
    return (base + cleanPath) || '/';
}

function getCsrfToken() {
    const input = document.querySelector('input[name="csrf_token"]');
    return input ? input.value : '';
}

function markAllRead(e) {
    if (e) {
        e.preventDefault();
        e.stopPropagation();
    }

    // Efeito visual imediato
    document.querySelectorAll('.notification-item.unread, .modal-notif-item.is-unread').forEach(item => {
        item.classList.remove('unread', 'is-unread', 'bg-light', 'bg-opacity-75');
    });
    document.querySelectorAll('.btn-mark-single').forEach(btn => btn.remove());
    
    const badges = document.querySelectorAll('.notification-badge, .notification-badge-count');
    badges.forEach(badge => {
        badge.textContent = '0';
        badge.style.display = 'none';
    });
    
    const btnTodas = document.getElementById('btnMarcarTodasLidasModal');
    if (btnTodas) btnTodas.style.display = 'none';

    const btnExcluirLidas = document.getElementById('btnExcluirNotificacoesLidas');
    if (btnExcluirLidas && document.querySelectorAll('.modal-notif-item').length > 0) {
        btnExcluirLidas.classList.remove('d-none');
    }

    // Requisição assíncrona ao backend
    const formData = new FormData();
    formData.append('csrf_token', getCsrfToken());

    fetch(getAppUrl('/pages/notificacoes/marcar_lidas.php'), {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).catch(err => console.error('Erro ao marcar notificações:', err));
}

function deleteReadNotifications(e) {
    if (e) {
        e.preventDefault();
        e.stopPropagation();
    }

    if (!confirm('Deseja excluir permanentemente todas as notificações já lidas?')) {
        return;
    }

    const btn = document.getElementById('btnExcluirNotificacoesLidas');
    if (btn) btn.disabled = true;

    const formData = new FormData();
    formData.append('csrf_token', getCsrfToken());

    fetch(getAppUrl('/pages/notificacoes/excluir_lidas.php'), {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(res => {
        if (res.status !== 'success') {
            throw new Error(res.message || 'Erro ao excluir notificações lidas.');
        }

        document.querySelectorAll('.modal-notif-item:not(.is-unread)').forEach(el => el.remove());
        document.querySelectorAll('.notification-item[data-notif-read="1"]').forEach(el => el.remove());

        if (btn) btn.classList.add('d-none');

        // Atualiza contadores dos filtros "Todas" e "Alertas Críticos"
        const remainingAll = document.querySelectorAll('.modal-notif-item').length;
        const remainingDanger = document.querySelectorAll('.modal-notif-item[data-type="danger"]').length;
        const allBadge = document.querySelector('.notif-filter-btn[data-filter="all"] .badge');
        const dangerBadge = document.querySelector('.notif-filter-btn[data-filter="danger"] .badge');
        if (allBadge) allBadge.textContent = String(remainingAll);
        if (dangerBadge) dangerBadge.textContent = String(remainingDanger);

        if (remainingAll === 0) {
            const listContainer = document.getElementById('modalNotificacoesList');
            if (listContainer) {
                listContainer.innerHTML = `
                    <div class="text-center py-5">
                        <i class="bi bi-bell-slash text-muted" style="font-size: 3.5rem;"></i>
                        <h5 class="mt-3 text-secondary">Nenhuma notificação encontrada</h5>
                        <p class="text-muted small">Você está em dia com todos os alertas do estoque.</p>
                    </div>
                `;
            }
        }
    })
    .catch(err => {
        alert(err.message || 'Erro ao excluir notificações lidas.');
    })
    .finally(() => {
        if (btn) btn.disabled = false;
    });
}

function markSingleRead(e, notifId) {
    if (e) {
        e.preventDefault();
        e.stopPropagation();
    }

    const item = document.querySelector(`.modal-notif-item[data-id="${notifId}"]`);
    if (item) {
        item.classList.remove('is-unread', 'bg-light', 'bg-opacity-75');
        item.setAttribute('data-notif-read', '1');
        const btn = item.querySelector('.btn-mark-single');
        if (btn) btn.remove();
    }

    const dropItem = document.querySelector(`.notification-item[data-notif-id="${notifId}"]`);
    if (dropItem) {
        dropItem.classList.remove('unread');
        dropItem.setAttribute('data-notif-read', '1');
    }

    const btnExcluirLidas = document.getElementById('btnExcluirNotificacoesLidas');
    if (btnExcluirLidas) {
        btnExcluirLidas.classList.remove('d-none');
    }

    const formData = new FormData();
    formData.append('csrf_token', getCsrfToken());
    formData.append('id', notifId);

    fetch(getAppUrl('/pages/notificacoes/marcar_lidas.php'), {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            const count = data.unread;
            document.querySelectorAll('.notification-badge-count').forEach(b => b.textContent = count);
            const topBadge = document.querySelector('.notification-badge');
            if (topBadge) {
                if (count > 0) {
                    topBadge.textContent = count > 99 ? '99+' : count;
                } else {
                    topBadge.style.display = 'none';
                }
            }
        }
    })
    .catch(err => console.error('Erro ao marcar notificação:', err));
}

let currentDetailNotifId = null;

function openNotificationDetail(data) {
    if (!data) return;
    currentDetailNotifId = data.id;

    const modalEl = document.getElementById('modalDetalheNotificacao');
    if (!modalEl) return;

    // Configurar mensagem e data
    const msgEl = document.getElementById('notifDetailMessage');
    const dateEl = document.getElementById('notifDetailDate');
    if (msgEl) msgEl.textContent = data.message || 'Sem detalhes informados.';
    if (dateEl) dateEl.innerHTML = `<i class="bi bi-clock me-1"></i>${data.date || ''}`;

    // Configurar Tipo e Cores
    const badgeEl = document.getElementById('notifDetailBadge');
    const iconEl = document.getElementById('notifDetailIcon');
    const iconWrapper = document.getElementById('notifDetailIconWrapper');
    const type = data.type || 'info';

    let badgeClass = 'bg-primary';
    let badgeLabel = 'Informativo';
    let iconClass = 'bi-info-circle-fill';
    let bgWrapperClass = 'bg-primary';

    if (type === 'danger') {
        badgeClass = 'bg-danger text-white';
        badgeLabel = 'Alerta Crítico';
        iconClass = 'bi-exclamation-triangle-fill';
        bgWrapperClass = 'bg-danger';
    } else if (type === 'warning') {
        badgeClass = 'bg-warning text-dark';
        badgeLabel = 'Aviso de Estoque';
        iconClass = 'bi-exclamation-circle-fill';
        bgWrapperClass = 'bg-warning';
    } else if (type === 'success') {
        badgeClass = 'bg-success text-white';
        badgeLabel = 'Sucesso';
        iconClass = 'bi-check-circle-fill';
        bgWrapperClass = 'bg-success';
    }

    if (badgeEl) {
        badgeEl.className = `badge px-3 py-2 fs-6 ${badgeClass}`;
        badgeEl.textContent = badgeLabel;
    }
    if (iconEl) iconEl.className = `bi ${iconClass} fs-5 text-white`;
    if (iconWrapper) iconWrapper.className = `rounded-circle p-2 me-2 d-flex align-items-center justify-content-center ${bgWrapperClass}`;

    // Configurar Status de Leitura
    const isRead = (data.read === '1' || data.read === true);
    const statusEl = document.getElementById('notifDetailStatus');
    const btnMarcar = document.getElementById('btnMarcarLidaDetail');

    if (statusEl) {
        if (isRead) {
            statusEl.className = 'badge bg-success-subtle text-success border border-success px-3 py-2';
            statusEl.innerHTML = '<i class="bi bi-check-circle me-1"></i>Lida';
        } else {
            statusEl.className = 'badge bg-danger-subtle text-danger border border-danger px-3 py-2';
            statusEl.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>Não Lida';
        }
    }

    if (btnMarcar) {
        btnMarcar.style.display = isRead ? 'none' : 'inline-block';
    }

    // Configurar Botão de Ação
    const actionWrapper = document.getElementById('notifDetailActionWrapper');
    const actionBtn = document.getElementById('notifDetailActionBtn');
    if (actionBtn && actionWrapper) {
        if (data.link && data.link !== '#' && data.link !== '') {
            actionBtn.href = data.link;
            actionWrapper.style.display = 'block';
        } else {
            actionWrapper.style.display = 'none';
        }
    }

    // Exibir payload estruturado para notificações de reposição
    const payloadWrapper = document.getElementById('notifDetailPayloadWrapper');
    if (payloadWrapper) {
        payloadWrapper.innerHTML = '';
        payloadWrapper.classList.add('d-none');

        if (data.category === 'reposicao' && data.payload) {
            try {
                const payload = typeof data.payload === 'string' ? JSON.parse(data.payload) : data.payload;
                if (payload && typeof payload === 'object') {
                    const daysText = (payload.days_remaining !== null && payload.days_remaining !== undefined)
                        ? `${Number(payload.days_remaining).toFixed(1).replace('.', ',')} dias`
                        : 'Sem previsão';
                    const avgText = (payload.effective_daily_avg !== null && payload.effective_daily_avg !== undefined)
                        ? `${Number(payload.effective_daily_avg).toFixed(2).replace('.', ',')} un/dia`
                        : '-';
                    const suggestedHtml = (payload.suggested_qty !== null && payload.suggested_qty !== undefined)
                        ? `<div class="mt-2 pt-2 border-top small">
                               <strong>Reposição sugerida:</strong> <span class="badge bg-danger">+${escapeHtml(String(payload.suggested_qty))} un</span>
                               ${payload.calculation_explanation ? `<div class="text-muted mt-1">${escapeHtml(payload.calculation_explanation)}</div>` : ''}
                           </div>`
                        : '';
                    const legacyHtml = payload.has_legacy_history && payload.legacy_warning
                        ? `<div class="alert alert-warning py-1 px-2 small mt-2 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>${escapeHtml(payload.legacy_warning)}</div>`
                        : '';

                    payloadWrapper.innerHTML = `
                        <div class="notif-payload-box">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="small text-uppercase fw-bold text-primary"><i class="bi bi-box-seam me-1"></i>Detalhes de Reposição</span>
                                ${payload.status_label ? `<span class="badge bg-danger-subtle text-danger border border-danger-subtle">${escapeHtml(payload.status_label)}</span>` : ''}
                            </div>
                            ${payload.product_name ? `<div class="fw-semibold text-dark mb-2">${escapeHtml(payload.product_name)}${payload.manufacturer_name ? ` <span class="text-muted fw-normal">(${escapeHtml(payload.manufacturer_name)})</span>` : ''}</div>` : ''}
                            <div class="replenishment-metrics">
                                <div><span class="replenishment-metric-label">Estoque Atual</span><span class="replenishment-metric-value">${escapeHtml(String(payload.stock ?? '-'))}</span></div>
                                <div><span class="replenishment-metric-label">Estoque Mín.</span><span class="replenishment-metric-value">${escapeHtml(String(payload.min_stock ?? '-'))}</span></div>
                                <div><span class="replenishment-metric-label">Vendido 30d / 90d</span><span class="replenishment-metric-value">${escapeHtml(String(payload.sold_30d ?? 0))} / ${escapeHtml(String(payload.sold_90d ?? 0))}</span></div>
                                <div><span class="replenishment-metric-label">Média Diária</span><span class="replenishment-metric-value">${avgText}</span></div>
                                <div><span class="replenishment-metric-label">Duração Est.</span><span class="replenishment-metric-value">${daysText}</span></div>
                            </div>
                            ${payload.justification ? `<p class="small text-dark mt-2 mb-0">${escapeHtml(payload.justification)}</p>` : ''}
                            ${suggestedHtml}
                            ${legacyHtml}
                            <div class="text-muted mt-2 pt-2 border-top" style="font-size: 0.75rem;">
                                <i class="bi bi-info-circle me-1"></i>Apenas sugestão de apoio à decisão. Nenhum pedido é gerado automaticamente.
                            </div>
                        </div>
                    `;
                    payloadWrapper.classList.remove('d-none');
                }
            } catch (err) {
                console.warn('Payload de notificação inválido:', err);
            }
        }
    }

    // Fechar modal de lista anterior se estiver aberto
    const modalListaEl = document.getElementById('modalNotificacoes');
    if (modalListaEl) {
        const bsModalLista = bootstrap.Modal.getInstance(modalListaEl);
        if (bsModalLista) bsModalLista.hide();
    }

    // Fechar dropdown de notificações se estiver aberto
    const dropdownMenu = document.querySelector('.notification-dropdown .dropdown-menu.show');
    if (dropdownMenu) {
        const toggle = document.querySelector('.notification-dropdown [data-bs-toggle="dropdown"]');
        if (toggle) {
            const bsDrop = bootstrap.Dropdown.getInstance(toggle);
            if (bsDrop) bsDrop.hide();
        }
    }

    // Abrir o modal de detalhes
    const bsModalDetail = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
    bsModalDetail.show();
}

function markCurrentDetailRead() {
    if (!currentDetailNotifId) return;

    markSingleRead(null, currentDetailNotifId);

    const statusEl = document.getElementById('notifDetailStatus');
    const btnMarcar = document.getElementById('btnMarcarLidaDetail');
    if (statusEl) {
        statusEl.className = 'badge bg-success-subtle text-success border border-success px-3 py-2';
        statusEl.innerHTML = '<i class="bi bi-check-circle me-1"></i>Lida';
    }
    if (btnMarcar) btnMarcar.style.display = 'none';
}

// Filtros interativos e cliques em notificações
document.addEventListener('DOMContentLoaded', function() {
    const filterButtons = document.querySelectorAll('.notif-filter-btn');
    const notifItems = document.querySelectorAll('.modal-notif-item');
    const notifListSection = document.getElementById('notifListSection');
    const replenishmentPanel = document.getElementById('replenishmentTabPanel');

    filterButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            filterButtons.forEach(b => b.classList.remove('active'));
            this.classList.add('active');

            const filter = this.getAttribute('data-filter');

            if (filter === 'replenishment') {
                if (notifListSection) notifListSection.classList.add('d-none');
                if (replenishmentPanel) replenishmentPanel.classList.remove('d-none');
                loadReplenishmentRecommendations(false);
                return;
            }

            if (notifListSection) notifListSection.classList.remove('d-none');
            if (replenishmentPanel) replenishmentPanel.classList.add('d-none');

            notifItems.forEach(item => {
                if (filter === 'all') {
                    item.style.display = '';
                } else if (filter === 'unread') {
                    item.style.display = item.classList.contains('is-unread') ? '' : 'none';
                } else if (filter === 'danger') {
                    item.style.display = (item.getAttribute('data-type') === 'danger') ? '' : 'none';
                }
            });
        });
    });

    // Delegar clique em qualquer elemento de notificação clicável
    document.addEventListener('click', function(e) {
        // Ignorar se clicou no botão de marcar individualmente
        if (e.target.closest('.btn-mark-single')) {
            return;
        }

        const clickable = e.target.closest('.notif-clickable');
        if (clickable) {
            e.preventDefault();
            e.stopPropagation();

            const notifData = {
                id: clickable.getAttribute('data-notif-id'),
                type: clickable.getAttribute('data-notif-type') || 'info',
                category: clickable.getAttribute('data-notif-category') || 'geral',
                payload: clickable.getAttribute('data-notif-payload') || '',
                message: clickable.getAttribute('data-notif-message') || '',
                date: clickable.getAttribute('data-notif-date') || '',
                link: clickable.getAttribute('data-notif-link') || '',
                read: clickable.getAttribute('data-notif-read') || '0'
            };

            openNotificationDetail(notifData);
        }
    });

    // Botão Voltar para a lista no modal de detalhes
    const btnVoltar = document.getElementById('btnVoltarListaNotif');
    if (btnVoltar) {
        btnVoltar.addEventListener('click', function() {
            const detailModalEl = document.getElementById('modalDetalheNotificacao');
            const listModalEl = document.getElementById('modalNotificacoes');

            if (detailModalEl) {
                const bsDetail = bootstrap.Modal.getInstance(detailModalEl);
                if (bsDetail) bsDetail.hide();
            }

            if (listModalEl) {
                setTimeout(() => {
                    const bsList = bootstrap.Modal.getInstance(listModalEl) || new bootstrap.Modal(listModalEl);
                    bsList.show();
                }, 300);
            }
        });
    }
});

let replenishmentDataCache = null;
let currentReplenishmentStatusFilter = 'all';

function escapeHtml(text) {
    if (text === null || text === undefined) return '';
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function loadReplenishmentRecommendations(force = false) {
    if (replenishmentDataCache && !force) {
        renderReplenishmentPanel(replenishmentDataCache);
        return;
    }

    const listEl = document.getElementById('replenishmentRecommendationsList');
    if (listEl) {
        listEl.innerHTML = `
            <div class="text-center py-4 text-muted">
                <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                Carregando recomendações de reposição...
            </div>`;
    }

    fetch(getAppUrl('/pages/notificacoes/reposicao.php'), {
        method: 'GET',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(res => {
        if (res.status === 'success' && res.data) {
            replenishmentDataCache = res.data;
            renderReplenishmentPanel(res.data);
        } else {
            throw new Error(res.message || 'Resposta inválida ao carregar reposição.');
        }
    })
    .catch(err => {
        if (listEl) {
            listEl.innerHTML = `<div class="alert alert-warning mb-0 small"><i class="bi bi-exclamation-triangle me-2"></i>Não foi possível carregar as recomendações de reposição (${escapeHtml(err.message)}).</div>`;
        }
    });
}

function renderReplenishmentPanel(data) {
    const summary = data.summary || {};
    const cComprar = document.getElementById('repCountComprarAgora');
    const cEsperar = document.getElementById('repCountPodeEsperar');
    const cInsuf = document.getElementById('repCountDadosInsuficientes');
    if (cComprar) cComprar.textContent = summary.comprar_agora ?? 0;
    if (cEsperar) cEsperar.textContent = summary.pode_esperar ?? 0;
    if (cInsuf) cInsuf.textContent = summary.dados_insuficientes ?? 0;

    const assumptionsEl = document.getElementById('replenishmentAssumptions');
    if (assumptionsEl) {
        assumptionsEl.textContent = data.assumptions_text || '';
    }

    // Preencher formulário de configurações
    if (data.settings) {
        const s = data.settings;
        const leadEl = document.getElementById('repLeadTime');
        const safetyEl = document.getElementById('repSafetyMargin');
        const horizonEl = document.getElementById('repHorizon');
        const minSalesEl = document.getElementById('repMinSales');
        if (leadEl && s.default_lead_time_days !== undefined) leadEl.value = s.default_lead_time_days;
        if (safetyEl && s.safety_margin_days !== undefined) safetyEl.value = s.safety_margin_days;
        if (horizonEl && s.planning_horizon_days !== undefined) horizonEl.value = s.planning_horizon_days;
        if (minSalesEl && s.min_sales_events !== undefined) minSalesEl.value = s.min_sales_events;
    }

    if (data.ai_config) {
        renderAiConfig(data.ai_config);
    }

    // Mais vendidos 30d / 90d
    const topEl = document.getElementById('replenishmentTopSellers');
    if (topEl) {
        const top30 = Array.isArray(data.top_sellers_30d) ? data.top_sellers_30d : [];
        const top90 = Array.isArray(data.top_sellers_90d) ? data.top_sellers_90d : [];

        const renderTopList = (items, emptyMsg) => {
            if (!items.length) return `<li class="list-group-item px-2 py-1 small text-muted">${emptyMsg}</li>`;
            return items.slice(0, 5).map(item => `
                <li class="list-group-item px-2 py-1 d-flex justify-content-between align-items-center small">
                    <span class="text-truncate me-2">${escapeHtml(item.product_name || item.name || '-')}</span>
                    <span class="badge bg-primary-subtle text-primary">${escapeHtml(String(item.total ?? item.sold_30d ?? item.sold_90d ?? item.total_sold ?? item.sold ?? 0))} un</span>
                </li>
            `).join('');
        };

        topEl.innerHTML = `
            <div class="col-12 col-md-6">
                <div class="card border h-100">
                    <div class="card-header py-1 px-2 bg-light small fw-bold text-dark">
                        <i class="bi bi-fire text-danger me-1"></i>Mais vendidos (30 dias)
                    </div>
                    <ul class="list-group list-group-flush">${renderTopList(top30, 'Sem vendas nos últimos 30 dias.')}</ul>
                </div>
            </div>
            <div class="col-12 col-md-6">
                <div class="card border h-100">
                    <div class="card-header py-1 px-2 bg-light small fw-bold text-dark">
                        <i class="bi bi-trophy text-warning me-1"></i>Mais vendidos (90 dias)
                    </div>
                    <ul class="list-group list-group-flush">${renderTopList(top90, 'Sem vendas nos últimos 90 dias.')}</ul>
                </div>
            </div>
        `;
    }

    renderReplenishmentRecommendations(data.recommendations || []);
}

function filterReplenishmentStatus(status, btnEl) {
    currentReplenishmentStatusFilter = status || 'all';
    document.querySelectorAll('.rep-status-filter-btn').forEach(b => b.classList.remove('active'));
    if (btnEl) btnEl.classList.add('active');
    if (replenishmentDataCache) {
        renderReplenishmentRecommendations(replenishmentDataCache.recommendations || []);
    }
}

function renderReplenishmentRecommendations(recommendations) {
    const listEl = document.getElementById('replenishmentRecommendationsList');
    if (!listEl) return;

    const filtered = currentReplenishmentStatusFilter === 'all'
        ? recommendations
        : recommendations.filter(r => r.status === currentReplenishmentStatusFilter);

    if (!filtered.length) {
        listEl.innerHTML = `<div class="text-center py-4 text-muted small">Nenhum produto encontrado para este filtro.</div>`;
        return;
    }

    listEl.innerHTML = filtered.map(rec => {
        const status = rec.status || 'dados_insuficientes';
        let badgeCls = 'bg-secondary';
        if (status === 'comprar_agora') badgeCls = 'bg-danger';
        else if (status === 'pode_esperar') badgeCls = 'bg-success';

        const daysText = (rec.days_remaining !== null && rec.days_remaining !== undefined)
            ? `${Number(rec.days_remaining).toFixed(1).replace('.', ',')} dias`
            : 'Sem previsão';
        const avgText = (rec.effective_daily_avg !== null && rec.effective_daily_avg !== undefined)
            ? `${Number(rec.effective_daily_avg).toFixed(2).replace('.', ',')} un/dia`
            : '0,00 un/dia';

        const suggestedHtml = (rec.suggested_qty !== null && rec.suggested_qty !== undefined && Number(rec.suggested_qty) > 0)
            ? `<div class="mt-2 p-2 rounded bg-danger-subtle border border-danger-subtle small">
                   <strong class="text-danger"><i class="bi bi-cart-plus me-1"></i>Reposição sugerida: ${escapeHtml(String(rec.suggested_qty))} un</strong>
                   ${rec.calculation_explanation ? `<div class="text-dark mt-1">${escapeHtml(rec.calculation_explanation)}</div>` : ''}
               </div>`
            : (rec.calculation_explanation ? `<div class="mt-2 small text-muted">${escapeHtml(rec.calculation_explanation)}</div>` : '');

        const legacyHtml = rec.has_legacy_history
            ? `<div class="alert alert-warning py-1 px-2 small mt-2 mb-0">
                   <i class="bi bi-exclamation-triangle-fill me-1"></i>${escapeHtml(rec.legacy_warning || 'Inclui saídas antigas sem classificação de motivo (legado).')}
               </div>`
            : '';

        return `
            <div class="replenishment-card status-${escapeHtml(status)}">
                <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap mb-2">
                    <div>
                        <strong class="text-dark">${escapeHtml(rec.product_name || 'Produto')}</strong>
                        ${rec.manufacturer_name ? `<span class="text-muted small ms-1">(${escapeHtml(rec.manufacturer_name)})</span>` : ''}
                    </div>
                    <span class="badge ${badgeCls}">${escapeHtml(rec.status_label || status)}</span>
                </div>
                <div class="replenishment-metrics mb-2">
                    <div><span class="replenishment-metric-label">Estoque Atual</span><span class="replenishment-metric-value">${escapeHtml(String(rec.stock ?? 0))}</span></div>
                    <div><span class="replenishment-metric-label">Estoque Mín.</span><span class="replenishment-metric-value">${escapeHtml(String(rec.min_stock ?? 0))}</span></div>
                    <div><span class="replenishment-metric-label">Vendido (30d / 90d)</span><span class="replenishment-metric-value">${escapeHtml(String(rec.sold_30d ?? 0))} / ${escapeHtml(String(rec.sold_90d ?? 0))}</span></div>
                    <div><span class="replenishment-metric-label">Média Diária</span><span class="replenishment-metric-value">${avgText}</span></div>
                    <div><span class="replenishment-metric-label">Duração Prev.</span><span class="replenishment-metric-value">${daysText}</span></div>
                </div>
                ${rec.justification ? `<p class="small text-dark mb-0">${escapeHtml(rec.justification)}</p>` : ''}
                ${suggestedHtml}
                ${legacyHtml}
            </div>
        `;
    }).join('');
}

function renderAiConfig(aiConfig) {
    const enabledEl = document.getElementById('repAiEnabled');
    const modelEl = document.getElementById('repAiModel');
    const keyStatusEl = document.getElementById('repAiKeyStatus');
    const keyInputEl = document.getElementById('repAiApiKey');
    const analyzeBtn = document.getElementById('btnAnalyzeReplenishmentAi');

    if (enabledEl) enabledEl.checked = Boolean(aiConfig.enabled);
    if (modelEl && aiConfig.model) {
        if (![...modelEl.options].some(o => o.value === aiConfig.model)) {
            const opt = document.createElement('option');
            opt.value = aiConfig.model;
            opt.textContent = aiConfig.model;
            modelEl.appendChild(opt);
        }
        modelEl.value = aiConfig.model;
    }
    if (keyStatusEl) {
        keyStatusEl.textContent = aiConfig.has_api_key
            ? `(configurada: ${aiConfig.api_key_masked})`
            : '(não configurada)';
    }
    if (keyInputEl) keyInputEl.value = '';
    if (analyzeBtn) analyzeBtn.disabled = !aiConfig.enabled;
}

function analyzeReplenishmentWithAi() {
    const btn = document.getElementById('btnAnalyzeReplenishmentAi');
    const resultEl = document.getElementById('replenishmentAiResult');
    if (!resultEl) return;

    resultEl.classList.remove('d-none');
    resultEl.innerHTML = `
        <div class="card border-primary bg-light">
            <div class="card-body p-3 small text-muted">
                <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                Consultando modelo gratuito OpenRouter com os dados reais do estoque...
            </div>
        </div>
    `;
    if (btn) btn.disabled = true;

    const formData = new FormData();
    formData.set('action', 'analyze_ai');
    formData.set('csrf_token', getCsrfToken());

    fetch(getAppUrl('/pages/notificacoes/reposicao.php'), {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(res => {
        if (res.status !== 'success' || !res.data || !res.data.ai_analysis) {
            throw new Error(res.message || 'Não foi possível gerar análise com IA.');
        }
        const ai = res.data.ai_analysis;
        if (res.data.ai_config) renderAiConfig(res.data.ai_config);

        const prioridadesHtml = Array.isArray(ai.prioridades) && ai.prioridades.length
            ? `<div class="mt-2"><strong class="small text-dark d-block mb-1">Prioridades sugeridas:</strong><ul class="mb-0 ps-3 small">${ai.prioridades.map(p => `<li>${escapeHtml(p)}</li>`).join('')}</ul></div>`
            : '';
        const alertasHtml = Array.isArray(ai.alertas) && ai.alertas.length
            ? `<div class="mt-2"><strong class="small text-warning-emphasis d-block mb-1">Pontos de atenção:</strong><ul class="mb-0 ps-3 small text-muted">${ai.alertas.map(a => `<li>${escapeHtml(a)}</li>`).join('')}</ul></div>`
            : '';

        resultEl.innerHTML = `
            <div class="card border-primary shadow-sm">
                <div class="card-header bg-primary-subtle text-primary-emphasis py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="small fw-bold"><i class="bi bi-stars me-1"></i>Análise Inteligente de Reposição (OpenRouter)</span>
                    <span class="badge bg-white text-dark border small">${escapeHtml(ai.model || 'OpenRouter')}</span>
                </div>
                <div class="card-body p-3">
                    <p class="small text-dark mb-0">${escapeHtml(ai.resumo || '')}</p>
                    ${prioridadesHtml}
                    ${alertasHtml}
                    <div class="mt-2 pt-2 border-top d-flex justify-content-between align-items-center text-muted" style="font-size: 0.75rem;">
                        <span>Sugestão de apoio à decisão — nenhum pedido é criado automaticamente.</span>
                        <span>${escapeHtml(ai.generated_at || '')}</span>
                    </div>
                </div>
            </div>
        `;
    })
    .catch(err => {
        resultEl.innerHTML = `
            <div class="alert alert-warning mb-0 small d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-exclamation-triangle me-2"></i>${escapeHtml(err.message)}</span>
                <button type="button" class="btn btn-sm btn-outline-dark" data-bs-toggle="collapse" data-bs-target="#collapseReplenishmentSettings">Configurar OpenRouter</button>
            </div>
        `;
    })
    .finally(() => {
        if (btn) btn.disabled = false;
    });
}

function saveReplenishmentSettings(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('formReplenishmentSettings');
    const feedback = document.getElementById('replenishmentSettingsFeedback');
    const btn = document.getElementById('btnSaveReplenishmentSettings');
    if (!form) return;

    const formData = new FormData(form);
    if (!formData.get('csrf_token')) {
        formData.set('csrf_token', getCsrfToken());
    }
    const aiEnabledEl = document.getElementById('repAiEnabled');
    if (aiEnabledEl) {
        formData.set('openrouter_enabled', aiEnabledEl.checked ? '1' : '0');
    }

    if (btn) btn.disabled = true;
    if (feedback) feedback.innerHTML = '<span class="text-muted">Salvando e recalculando...</span>';

    fetch(getAppUrl('/pages/notificacoes/reposicao.php'), {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(res => {
        if (res.status === 'success' && res.data) {
            replenishmentDataCache = res.data;
            renderReplenishmentPanel(res.data);
            if (feedback) feedback.innerHTML = '<span class="text-success fw-medium"><i class="bi bi-check-circle me-1"></i>Parâmetros atualizados!</span>';
        } else {
            throw new Error(res.message || 'Erro ao salvar parâmetros.');
        }
    })
    .catch(err => {
        if (feedback) feedback.innerHTML = `<span class="text-danger"><i class="bi bi-exclamation-circle me-1"></i>${escapeHtml(err.message)}</span>`;
    })
    .finally(() => {
        if (btn) btn.disabled = false;
    });
}

function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    const mainWrapper = document.getElementById('mainWrapper');
    const content = document.getElementById('content');
    if (sidebar) sidebar.classList.toggle('active');
    if (mainWrapper) mainWrapper.classList.toggle('collapsed');
    if (content) content.classList.toggle('collapsed');
}
