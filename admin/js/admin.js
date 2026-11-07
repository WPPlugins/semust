/**
 * SEMUST SEO Admin JavaScript
 *
 * @package SEMUST
 */

document.addEventListener('DOMContentLoaded', function() {
    // API key show/hide toggle
    var toggleBtn = document.getElementById('semust_toggle_key');
    if (toggleBtn) {
        toggleBtn.addEventListener('click', function() {
            var input = document.getElementById('semust_api_key');
            var btn = this;
            if (input.type === 'password') {
                input.type = 'text';
                btn.textContent = semustAdmin.hideText;
            } else {
                input.type = 'password';
                btn.textContent = semustAdmin.showText;
            }
        });
    }

    // =========================================================================
    // Main Page Tabs (API Connection / llms.txt Generator)
    // =========================================================================

    var mainTabs = document.querySelectorAll('.semust-main-tab');
    mainTabs.forEach(function(tab) {
        tab.addEventListener('click', function() {
            var target = this.getAttribute('data-main-tab');
            // Deactivate all
            mainTabs.forEach(function(t) { t.classList.remove('semust-main-tab--active'); });
            document.querySelectorAll('.semust-main-tab-content').forEach(function(c) {
                c.classList.remove('semust-main-tab-content--active');
            });
            // Activate target
            this.classList.add('semust-main-tab--active');
            var content = document.getElementById('semust-maintab-' + target);
            if (content) content.classList.add('semust-main-tab-content--active');
            // Update URL hash for persistence
            if (history.replaceState) {
                history.replaceState(null, '', '#' + target);
            }
        });
    });

    // Restore tab from URL hash on page load
    if (window.location.hash) {
        var hashTab = window.location.hash.substring(1);
        var targetTab = document.querySelector('.semust-main-tab[data-main-tab="' + hashTab + '"]');
        if (targetTab) {
            targetTab.click();
        }
    }

    // =========================================================================
    // Searchable Checkbox Lists (categories/tags)
    // =========================================================================

    document.querySelectorAll('.semust-searchable-list').forEach(function(list) {
        var searchInput = list.querySelector('.semust-search-input');
        var items = list.querySelectorAll('.semust-searchable-item');
        var countEl = list.querySelector('.semust-searchable-list-count');
        var selectAllBtn = list.querySelector('.semust-select-all');
        var deselectAllBtn = list.querySelector('.semust-deselect-all');
        var totalCount = items.length;

        // Search filter
        if (searchInput) {
            searchInput.addEventListener('input', function() {
                var query = this.value.toLowerCase().trim();
                var visibleCount = 0;
                items.forEach(function(item) {
                    var name = item.getAttribute('data-name') || '';
                    if (!query || name.indexOf(query) !== -1) {
                        item.classList.remove('semust-hidden');
                        visibleCount++;
                    } else {
                        item.classList.add('semust-hidden');
                    }
                });
                if (countEl) {
                    countEl.textContent = query
                        ? visibleCount + ' / ' + totalCount
                        : totalCount + ' items';
                }
            });
        }

        // Select All (visible only)
        if (selectAllBtn) {
            selectAllBtn.addEventListener('click', function() {
                items.forEach(function(item) {
                    if (!item.classList.contains('semust-hidden')) {
                        var cb = item.querySelector('input[type="checkbox"]');
                        if (cb) cb.checked = true;
                    }
                });
            });
        }

        // Deselect All (visible only)
        if (deselectAllBtn) {
            deselectAllBtn.addEventListener('click', function() {
                items.forEach(function(item) {
                    if (!item.classList.contains('semust-hidden')) {
                        var cb = item.querySelector('input[type="checkbox"]');
                        if (cb) cb.checked = false;
                    }
                });
            });
        }
    });

    // =========================================================================
    // llms.txt Generator
    // =========================================================================

    var llmsEnabled = document.getElementById('semust_llms_enabled');
    var llmsOptions = document.getElementById('semust-llms-options');
    var generateCard = document.getElementById('semust-llms-generate-card');
    var previewCard = document.getElementById('semust-llms-preview-card');
    var isGenerating = false;

    // Warn user before leaving page during generation
    window.addEventListener('beforeunload', function(e) {
        if (isGenerating) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    // Toggle llms options visibility
    if (llmsEnabled && llmsOptions) {
        llmsEnabled.addEventListener('change', function() {
            llmsOptions.style.display = this.checked ? '' : 'none';
            if (generateCard) generateCard.style.display = this.checked ? '' : 'none';
        });
    }

    // Tab switching
    var tabs = document.querySelectorAll('.semust-tab');
    tabs.forEach(function(tab) {
        tab.addEventListener('click', function() {
            var target = this.getAttribute('data-tab');
            tabs.forEach(function(t) { t.classList.remove('semust-tab--active'); });
            document.querySelectorAll('.semust-tab-content').forEach(function(c) { c.style.display = 'none'; });
            this.classList.add('semust-tab--active');
            var content = document.getElementById('semust-tab-' + target);
            if (content) content.style.display = '';
        });
    });

    // Generate llms.txt button
    var generateBtn = document.getElementById('semust-llms-generate-btn');
    if (generateBtn) {
        generateBtn.addEventListener('click', function() {
            if (!isGenerating) {
                generateLlmsTxt();
            }
        });
    }

    /**
     * Main generation flow: discover -> batch process -> finalize
     */
    function generateLlmsTxt() {
        var btn = document.getElementById('semust-llms-generate-btn') || document.getElementById('wizard-generate-btn');
        var progressWrap = document.getElementById('semust-llms-progress');
        var progressBar = document.getElementById('semust-llms-progress-bar');
        var progressText = document.getElementById('semust-llms-progress-text');
        var liveLog = document.getElementById('semust-llms-live-log');

        isGenerating = true;
        btn.disabled = true;
        btn.textContent = semustAdmin.discoveringText;
        progressWrap.style.display = '';
        liveLog.style.display = '';
        liveLog.innerHTML = '';
        progressBar.style.width = '0%';
        progressText.textContent = semustAdmin.discoveringText;

        function onComplete() {
            isGenerating = false;
            btn.disabled = false;
            btn.textContent = semustAdmin.generateText;
        }

        function onError(err) {
            var msg = err && err.message ? err.message : String(err || 'Unknown error');

            // Another run holds the lock: not a failure, and releasing the lock
            // here would break that run. Show the server's message as-is.
            if (err && err.code === 'semust_llms_in_progress') {
                progressText.textContent = msg;
                addLogEntry('info', msg);
                onComplete();
                return;
            }

            progressText.textContent = semustAdmin.errorText;
            addLogEntry('warn', semustAdmin.errorText + ': ' + msg);
            onComplete();

            // Release this run's lock so "try again" works immediately instead of
            // hitting "already in progress" for the next 3 minutes.
            ajaxPost('semust_llms_cancel', {}).catch(function() {});
        }

        // Step 1: Discover URLs
        ajaxPost('semust_llms_discover', {}).then(function(data) {
            var total = data.total;
            var batchSize = data.batch_size || 50;

            addLogEntry('info', data.message);
            if (data.warning) {
                addLogEntry('warn', data.warning);
            }
            progressText.textContent = '0 / ' + total + ' URLs';

            if (total === 0) {
                progressText.textContent = 'No URLs found.';
                onComplete();
                return;
            }

            // Step 2: Process batches sequentially
            processBatches(0, total, batchSize).then(function() {
                // Step 3: Finalize
                btn.textContent = semustAdmin.finalizingText;
                progressText.textContent = semustAdmin.finalizingText;

                return ajaxPost('semust_llms_finalize', {});
            }).then(function(finalData) {
                progressBar.style.width = '100%';
                progressText.textContent = semustAdmin.successText;
                onComplete();

                addLogEntry('ok', semustAdmin.successText +
                    ' (' + finalData.stats.total + ' URLs, ' +
                    finalData.stats.with_description + ' with descriptions)');

                // Update preview
                var preview = document.getElementById('semust-llms-preview');
                if (preview) {
                    preview.value = finalData.content;
                }

                if (previewCard) {
                    previewCard.style.display = '';
                }

                // Update status
                var statusDiv = document.getElementById('semust-llms-status');
                if (statusDiv) {
                    statusDiv.innerHTML = '<span class="semust-status semust-status--connected">' +
                        escapeHtml('Last generated: ' + finalData.generated_at +
                        ' (' + finalData.stats.total + ' URLs)') + '</span>';
                }

            }).catch(onError);

        }).catch(onError);
    }

    /**
     * Recursively process URL batches
     */
    function processBatches(offset, total, batchSize) {
        if (offset >= total) {
            return Promise.resolve();
        }

        // The setup wizard renders wizard-generate-btn instead of the settings-page button.
        var btn = document.getElementById('semust-llms-generate-btn') || document.getElementById('wizard-generate-btn');
        var progressBar = document.getElementById('semust-llms-progress-bar');
        var progressText = document.getElementById('semust-llms-progress-text');

        if (btn) {
            btn.textContent = semustAdmin.processingText;
        }

        return ajaxPost('semust_llms_process_batch', {
            offset: offset,
            batch_size: batchSize
        }).then(function(data) {
            var pct = Math.min(Math.round((data.processed / total) * 100), 99);
            progressBar.style.width = pct + '%';
            progressText.textContent = data.processed + ' / ' + total + ' URLs (' + pct + '%)';

            if (data.log && data.log.length) {
                data.log.forEach(function(entry) {
                    var status = entry.status === 'ok' ? 'ok' : 'warn';
                    var path = entry.url;
                    try { path = new URL(entry.url).pathname; } catch(e) {}

                    var msg = path;
                    if (entry.description) {
                        msg += ' \u2014 "' + entry.description + '"';
                    }
                    if (entry.desc_source && entry.desc_source !== 'none') {
                        msg += ' (' + entry.desc_source + ')';
                    } else if (status === 'warn') {
                        msg += ' \u2014 No description found';
                    }
                    addLogEntry(status, msg);
                });
            }

            if (data.done) {
                return Promise.resolve();
            }

            return processBatches(data.offset, total, batchSize);
        });
    }

    /**
     * POST to admin-ajax.php with timeout and robust error handling
     */
    function ajaxPost(action, extraData) {
        var formData = new FormData();
        formData.append('action', action);
        formData.append('nonce', semustAdmin.llmsNonce);

        for (var key in extraData) {
            if (extraData.hasOwnProperty(key)) {
                formData.append(key, extraData[key]);
            }
        }

        // 60s timeout via AbortController (generous for slow hosts)
        var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var timeoutId = null;
        if (controller) {
            timeoutId = setTimeout(function() { controller.abort(); }, 60000);
        }

        var fetchOptions = {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        };
        if (controller) {
            fetchOptions.signal = controller.signal;
        }

        return fetch(semustAdmin.ajaxUrl, fetchOptions)
            .then(function(response) {
                if (timeoutId) clearTimeout(timeoutId);

                // Check content type before parsing JSON
                var contentType = response.headers.get('content-type') || '';
                if (!contentType.includes('application/json')) {
                    throw new Error('Server returned an unexpected response (HTTP ' + response.status + '). Check PHP error logs.');
                }
                if (!response.ok) {
                    throw new Error('Server error: HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function(json) {
                if (json && json.success) {
                    return json.data;
                }
                var msg = 'Unknown error';
                if (json && json.data) {
                    msg = typeof json.data === 'string' ? json.data : (json.data.message || msg);
                }
                var error = new Error(msg);
                error.code = json && json.data && json.data.code;
                throw error;
            })
            .catch(function(err) {
                if (timeoutId) clearTimeout(timeoutId);
                // Convert AbortError to friendly message
                if (err && err.name === 'AbortError') {
                    throw new Error('Request timed out. Your server may be overloaded. Try reducing max entries.');
                }
                throw err;
            });
    }

    /**
     * Add entry to the live log
     */
    function addLogEntry(status, message) {
        var liveLog = document.getElementById('semust-llms-live-log');
        if (!liveLog) return;

        var div = document.createElement('div');
        div.className = 'semust-log-entry semust-log-entry--' + status;

        var icon = status === 'ok' ? '\u2713 ' : (status === 'warn' ? '\u26A0 ' : '\u2139 ');
        div.textContent = icon + message;

        liveLog.appendChild(div);
        liveLog.scrollTop = liveLog.scrollHeight;
    }

    /**
     * Escape HTML for safe insertion
     */
    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    // =========================================================================
    // Setup Wizard
    // =========================================================================

    var wizardPanel1 = document.getElementById('wizard-step-1');
    if (wizardPanel1) {
        initWizard();
    }

    function initWizard() {
        var verifyBtn = document.getElementById('wizard-verify-btn');
        var nextBtn1 = document.getElementById('wizard-next-1');
        var nextBtn2 = document.getElementById('wizard-next-2');
        var wizardGenerateBtn = document.getElementById('wizard-generate-btn');
        var apiKeyVerified = false;

        // Back buttons
        document.querySelectorAll('.wizard-back-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var backTo = parseInt(this.getAttribute('data-back'), 10);
                wizardGoTo(backTo);
            });
        });

        // Step 1: Verify API key
        if (verifyBtn) {
            verifyBtn.addEventListener('click', function() {
                var apiKey = document.getElementById('wizard-api-key').value.trim();
                var resultDiv = document.getElementById('wizard-verify-result');
                verifyBtn.disabled = true;
                verifyBtn.textContent = semustAdmin.verifyingText;
                resultDiv.innerHTML = '';

                ajaxPost('semust_verify_key', { api_key: apiKey }).then(function(data) {
                    resultDiv.innerHTML = '<div class="semust-status semust-status--connected" style="margin-top:12px;">' +
                        escapeHtml(data.message) + '</div>';
                    apiKeyVerified = true;
                    nextBtn1.disabled = false;
                    verifyBtn.textContent = semustAdmin.verifyText;
                    verifyBtn.disabled = false;
                }).catch(function(err) {
                    resultDiv.innerHTML = '<div class="semust-status semust-status--disconnected" style="margin-top:12px;">' +
                        escapeHtml(err.message || 'Verification failed') + '</div>';
                    apiKeyVerified = false;
                    nextBtn1.disabled = true;
                    verifyBtn.textContent = semustAdmin.verifyText;
                    verifyBtn.disabled = false;
                });
            });
        }

        // Step 1: "Skip Setup" must not throw away a key the user typed.
        // Verifying already saves it, so this only covers the case where the
        // user filled the field and skipped without clicking Verify.
        var skipBtn = document.getElementById('wizard-skip-btn');
        if (skipBtn) {
            skipBtn.addEventListener('click', function(e) {
                var field = document.getElementById('wizard-api-key');
                var apiKey = field ? field.value.trim() : '';

                if (!apiKey || apiKeyVerified) {
                    return; // nothing to lose — follow the link as-is
                }

                e.preventDefault();
                var target = skipBtn.getAttribute('href');

                ajaxPost('semust_verify_key', { api_key: apiKey })
                    .then(function() { window.location.href = target; })
                    .catch(function() { window.location.href = target; });
            });
        }

        // Step 1 -> 2: Check llms.txt existence, then advance
        if (nextBtn1) {
            nextBtn1.addEventListener('click', function() {
                if (!apiKeyVerified) return;

                var checkResult = document.getElementById('wizard-llms-check-result');
                checkResult.style.display = '';
                checkResult.innerHTML = '<p>' + escapeHtml(semustAdmin.checkingLlmsText) + '</p>';

                ajaxPost('semust_check_llms_exists', {}).then(function(data) {
                    if (data.exists && data.type === 'file') {
                        checkResult.innerHTML = '<div class="semust-status semust-status--disconnected">' +
                            escapeHtml(data.message) + '<br>' +
                            escapeHtml(semustAdmin.llmsFileWarning || 'SEMUST will not override the existing file.') +
                            '</div>';
                    } else if (data.exists && data.type === 'plugin') {
                        checkResult.innerHTML = '<div class="semust-info"><p>' +
                            escapeHtml(data.message) + '</p></div>';
                    } else {
                        checkResult.innerHTML = '<div class="semust-status semust-status--connected">' +
                            escapeHtml(data.message) + '</div>';
                    }
                    wizardGoTo(2);
                }).catch(function() {
                    // If check fails, still proceed
                    checkResult.style.display = 'none';
                    wizardGoTo(2);
                });
            });
        }

        // Step 2 -> 3: Save wizard settings
        if (nextBtn2) {
            nextBtn2.addEventListener('click', function() {
                nextBtn2.disabled = true;
                nextBtn2.textContent = semustAdmin.savingText;

                // Gather form data
                var postTypes = [];
                document.querySelectorAll('.wizard-post-type:checked').forEach(function(cb) {
                    postTypes.push(cb.value);
                });

                var formData = {
                    api_key: document.getElementById('wizard-api-key').value.trim(),
                    llms_schedule: document.getElementById('wizard-schedule').value,
                    llms_include_sitemap: document.getElementById('wizard-sitemap').checked ? '1' : '0',
                    llms_site_description: document.getElementById('wizard-site-description').value,
                };

                // Build FormData manually for array
                var fd = new FormData();
                fd.append('action', 'semust_wizard_save');
                fd.append('nonce', semustAdmin.wizardNonce);
                for (var key in formData) {
                    if (formData.hasOwnProperty(key)) {
                        fd.append(key, formData[key]);
                    }
                }
                postTypes.forEach(function(pt) {
                    fd.append('llms_post_types[]', pt);
                });

                fetch(semustAdmin.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: fd
                }).then(function(r) { return r.json(); })
                .then(function(json) {
                    if (json.success) {
                        // Update summary
                        var scheduleText = document.getElementById('wizard-schedule');
                        var days = scheduleText.value;
                        var summarySchedule = document.getElementById('wizard-summary-schedule');
                        if (summarySchedule) {
                            summarySchedule.textContent = '\u2713 ' + semustAdmin.autoUpdateText.replace('%d', days);
                        }
                        wizardGoTo(3);
                    } else {
                        var msg = json.data && json.data.message ? json.data.message : 'Save failed';
                        alert(msg);
                    }
                    nextBtn2.disabled = false;
                    nextBtn2.textContent = semustAdmin.savingText.replace('...', '') + ' & Continue \u2192';
                }).catch(function(err) {
                    alert(err.message || 'Save failed');
                    nextBtn2.disabled = false;
                });
            });
        }

        // Step 3: Generate llms.txt (reuses the main generateLlmsTxt flow)
        if (wizardGenerateBtn) {
            wizardGenerateBtn.addEventListener('click', function() {
                generateLlmsTxt();
            });
        }
    }

    /**
     * Navigate wizard to a step
     */
    function wizardGoTo(step) {
        // Hide all panels
        for (var i = 1; i <= 3; i++) {
            var panel = document.getElementById('wizard-step-' + i);
            if (panel) panel.style.display = 'none';
        }

        // Show target panel
        var target = document.getElementById('wizard-step-' + step);
        if (target) target.style.display = '';

        // Update step indicators
        document.querySelectorAll('.semust-wizard-step').forEach(function(el) {
            var s = parseInt(el.getAttribute('data-step'), 10);
            el.classList.remove('active', 'completed');
            if (s < step) {
                el.classList.add('completed');
            } else if (s === step) {
                el.classList.add('active');
            }
        });

        // Update connecting lines
        for (var j = 1; j < 3; j++) {
            var line = document.getElementById('wizard-line-' + j);
            if (line) {
                if (j < step) {
                    line.classList.add('completed');
                } else {
                    line.classList.remove('completed');
                }
            }
        }
    }
});
