(function () {
    'use strict';

    function generateIdempotencyKey() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return 'idem-' + window.crypto.randomUUID();
        }
        const bytes = new Uint8Array(16);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (let i = 0; i < bytes.length; i++) {
                bytes[i] = Math.floor(Math.random() * 256);
            }
        }
        return 'idem-' + Array.from(bytes, function (b) {
            return b.toString(16).padStart(2, '0');
        }).join('');
    }

    function generatePreviewRef(prefix) {
        const now = new Date();
        const pad = function (n) { return String(n).padStart(2, '0'); };
        const ts = now.getUTCFullYear() +
            pad(now.getUTCMonth() + 1) +
            pad(now.getUTCDate()) +
            pad(now.getUTCHours()) +
            pad(now.getUTCMinutes()) +
            pad(now.getUTCSeconds());
        const rand = Math.floor(100000 + Math.random() * 899999);
        return prefix + ts + rand;
    }

    function formatInrAmount(num) {
        const val = Number.isFinite(num) ? Math.max(0, num) : 0;
        const paise = Math.round(val * 100);
        const rupees = Math.floor(paise / 100);
        const rem = String(paise % 100).padStart(2, '0');
        return '₹' + rupees.toLocaleString('en-IN') + '.' + rem;
    }

    // 1. Populate idempotency keys on financial forms and guard double-submit
    document.querySelectorAll('form[data-idempotent-form]').forEach(function (form) {
        let keyInput = form.querySelector('input[name="idempotency_key"]');
        if (!keyInput) {
            keyInput = document.createElement('input');
            keyInput.type = 'hidden';
            keyInput.name = 'idempotency_key';
            form.appendChild(keyInput);
        }
        if (!keyInput.value) {
            keyInput.value = generateIdempotencyKey();
        }

        if (form.hasAttribute('data-gateway-form')) {
            return;
        }

        form.addEventListener('submit', function (event) {
            const confirmMsg = form.getAttribute('data-confirm');
            if (confirmMsg && !window.confirm(confirmMsg)) {
                event.preventDefault();
                return;
            }
            if (!keyInput.value) {
                keyInput.value = generateIdempotencyKey();
            }
            const submitter = event.submitter || form.querySelector('button[type="submit"]');
            if (submitter && !submitter.disabled) {
                submitter.disabled = true;
                submitter.textContent = 'Processing...';
            }
        });
    });

    // 2. General confirmation handler for non-idempotent state forms
    document.querySelectorAll('form[data-confirm]:not([data-idempotent-form])').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            const msg = form.getAttribute('data-confirm');
            if (msg && !window.confirm(msg)) {
                event.preventDefault();
            }
        });
    });

    // 3. Navbar Notification Bell Popover & Quick Action Triggers
    const bellBtn = document.getElementById('notifBellBtn');
    const notifPopover = document.getElementById('notifPopover');
    if (bellBtn && notifPopover) {
        bellBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            const open = notifPopover.classList.toggle('is-open');
            bellBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        document.addEventListener('click', function (e) {
            if (!notifPopover.contains(e.target) && e.target !== bellBtn) {
                notifPopover.classList.remove('is-open');
                bellBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    document.querySelectorAll('[data-add-funds-trigger]').forEach(function (trigger) {
        trigger.addEventListener('click', function (e) {
            const inlineCard = document.getElementById('gatewayTopupCard');
            const modal = document.getElementById('gatewayDepositModal');
            if (inlineCard) {
                e.preventDefault();
                inlineCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
                const amt = document.getElementById('gwDepositAmount');
                if (amt) amt.focus();
            } else if (modal) {
                e.preventDefault();
                modal.classList.add('is-open');
            }
        });
    });

    document.querySelectorAll('[data-withdraw-trigger]').forEach(function (trigger) {
        trigger.addEventListener('click', function (e) {
            const inlineCard = document.getElementById('gatewayWithdrawCard');
            const modal = document.getElementById('gatewayWithdrawModal');
            if (inlineCard) {
                e.preventDefault();
                inlineCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
                const amt = document.getElementById('gwWithdrawAmount');
                if (amt) amt.focus();
            } else if (modal) {
                e.preventDefault();
                modal.classList.add('is-open');
            }
        });
    });

    // 4. Modal Open / Close Controls
    function closeAllModals() {
        document.querySelectorAll('.modal-backdrop.is-open').forEach(function (m) {
            m.classList.remove('is-open');
        });
    }

    document.querySelectorAll('[data-open-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const id = btn.getAttribute('data-open-modal');
            const modal = document.getElementById(id);
            if (modal) {
                modal.classList.add('is-open');
            }
        });
    });

    document.querySelectorAll('[data-close-modal]').forEach(function (btn) {
        btn.addEventListener('click', closeAllModals);
    });

    document.querySelectorAll('.modal-backdrop').forEach(function (backdrop) {
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) {
                closeAllModals();
            }
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeAllModals();
            if (notifPopover) {
                notifPopover.classList.remove('is-open');
            }
        }
    });

    // 5. Project & Freelancer Milestone Stepper + Submission Version Switcher
    const stepper = document.getElementById('projectMilestoneStepper');
    if (stepper) {
        const stepBtns = stepper.querySelectorAll('[data-select-milestone]');
        const panels = document.querySelectorAll('[data-milestone-panel]');

        stepBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                const targetId = btn.getAttribute('data-select-milestone');
                stepBtns.forEach(function (b) {
                    b.classList.toggle('is-selected', b.getAttribute('data-select-milestone') === targetId);
                });
                panels.forEach(function (p) {
                    const match = p.getAttribute('data-milestone-panel') === targetId;
                    p.classList.toggle('is-active', match);
                    if (match && window.innerWidth < 960) {
                        p.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                });
            });
        });
    }

    document.querySelectorAll('[data-sub-tab]').forEach(function (tabBtn) {
        tabBtn.addEventListener('click', function () {
            const key = tabBtn.getAttribute('data-sub-tab');
            const msPrefix = key.split('-')[0] + '-';
            const parentPanel = tabBtn.closest('.milestone-panel');
            if (!parentPanel) return;

            parentPanel.querySelectorAll('[data-sub-tab]').forEach(function (t) {
                t.classList.toggle('is-active', t.getAttribute('data-sub-tab') === key);
            });
            parentPanel.querySelectorAll('[data-sub-pane]').forEach(function (p) {
                if (p.getAttribute('data-sub-pane').startsWith(msPrefix)) {
                    p.classList.toggle('is-active', p.getAttribute('data-sub-pane') === key);
                }
            });
        });
    });

    // 5b. Freelancer Deliverable Dropzone File Pill Indicator
    document.querySelectorAll('.js-dropzone-input').forEach(function (fileInput) {
        fileInput.addEventListener('change', function () {
            const wrap = fileInput.closest('.deliverable-dropzone');
            const labelEl = wrap ? wrap.querySelector('.js-dropzone-file-label') : null;
            if (!labelEl) return;

            const files = fileInput.files;
            if (!files || files.length === 0) {
                labelEl.textContent = 'Attach Deliverables (.pdf, .zip, .png, .txt)';
                return;
            }
            let totalBytes = 0;
            for (let i = 0; i < files.length; i++) {
                totalBytes += files[i].size;
            }
            const kb = (totalBytes / 1024).toFixed(1);
            labelEl.textContent = files.length === 1
                ? files[0].name + ' · ' + kb + ' KB'
                : files.length + ' files selected · ' + kb + ' KB';
        });
    });

    // 6. Simulated Payment Gateway Deposit Controller
    const depositForm = document.getElementById('gatewayDepositForm');
    if (depositForm) {
        const tabs = depositForm.querySelectorAll('[data-gw-method]');
        const panels = depositForm.querySelectorAll('[data-gw-panel]');
        const methodInput = depositForm.querySelector('input[name="gateway_method"]');
        const instrumentInput = depositForm.querySelector('input[name="gateway_instrument"]');
        const amountInput = document.getElementById('gwDepositAmount');
        const receiptBox = document.getElementById('gwDepositReceipt');
        const submitBtn = document.getElementById('gwDepositSubmitBtn');
        const errorBox = document.getElementById('gwDepositError');

        function syncDepositButtonLabel() {
            const val = parseFloat(amountInput.value);
            if (depositForm.dataset.gatewayConfirmed !== '1' && !submitBtn.disabled) {
                submitBtn.textContent = 'Confirm & Credit ' + formatInrAmount(Number.isFinite(val) ? val : 0);
            }
        }

        amountInput.addEventListener('input', syncDepositButtonLabel);
        syncDepositButtonLabel();

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                const mode = tab.getAttribute('data-gw-method');
                methodInput.value = mode;
                tabs.forEach(function (t) { t.classList.toggle('is-active', t === tab); });
                panels.forEach(function (p) {
                    p.classList.toggle('is-active', p.getAttribute('data-gw-panel') === mode);
                });
                const step2Label = document.querySelector('#gwDepStep2 span:first-child');
                if (step2Label) {
                    step2Label.textContent = mode === 'UPI'
                        ? '2. UPI Auth Verified'
                        : (mode === 'CARD' ? '2. 3DS Card Auth Verified' : '2. Bank Auth Verified');
                }
            });
        });

        depositForm.querySelectorAll('[data-preset-amount]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                amountInput.value = btn.getAttribute('data-preset-amount');
                syncDepositButtonLabel();
            });
        });

        depositForm.addEventListener('submit', function (event) {
            if (depositForm.dataset.gatewayConfirmed === '1') {
                return;
            }
            event.preventDefault();
            errorBox.style.display = 'none';

            const amt = parseFloat(amountInput.value);
            if (!Number.isFinite(amt) || amt < 100 || amt > 500000) {
                errorBox.textContent = 'Enter a deposit amount between ₹100.00 and ₹5,00,000.00.';
                errorBox.style.display = 'flex';
                return;
            }

            const mode = methodInput.value;
            let instr = '';
            if (mode === 'UPI') {
                const upi = (document.getElementById('gwUpiId').value || '').trim();
                if (!upi || !upi.includes('@')) {
                    errorBox.textContent = 'Enter a valid UPI ID (e.g. finance@okaxis).';
                    errorBox.style.display = 'flex';
                    return;
                }
                instr = upi;
            } else if (mode === 'CARD') {
                const num = (document.getElementById('gwCardNum').value || '').replace(/\s+/g, '');
                const exp = (document.getElementById('gwCardExp').value || '').trim();
                const cvv = (document.getElementById('gwCardCvv').value || '').trim();
                if (num.length < 12 || !exp || cvv.length < 3) {
                    errorBox.textContent = 'Enter valid simulated card number, expiry, and CVV.';
                    errorBox.style.display = 'flex';
                    return;
                }
                instr = 'CARD ****' + num.slice(-4);
            } else {
                instr = document.getElementById('gwNetBank').value || 'HDFC Bank';
            }
            instrumentInput.value = instr;

            submitBtn.disabled = true;
            submitBtn.textContent = 'Processing Gateway...';
            receiptBox.classList.remove('is-visible');

            const s1 = document.getElementById('gwDepStep1');
            const s2 = document.getElementById('gwDepStep2');
            const s3 = document.getElementById('gwDepStep3');
            [s1, s2, s3].forEach(function (s) {
                s.classList.remove('is-active', 'is-done');
                s.querySelector('.step-state').textContent = 'WAIT';
            });

            s1.classList.add('is-active');
            s1.querySelector('.step-state').textContent = 'ACTIVE';

            setTimeout(function () {
                s1.classList.remove('is-active');
                s1.classList.add('is-done');
                s1.querySelector('.step-state').textContent = 'DONE';
                s2.classList.add('is-active');
                s2.querySelector('.step-state').textContent = 'VERIFYING';
            }, 380);

            setTimeout(function () {
                s2.classList.remove('is-active');
                s2.classList.add('is-done');
                s2.querySelector('.step-state').textContent = 'DONE';
                s3.classList.add('is-active');
                s3.querySelector('.step-state').textContent = 'SETTLING';

                const simUtr = generatePreviewRef('UTR');
                receiptBox.textContent = 'Ledger Settled · ' + simUtr;
                receiptBox.classList.add('is-visible');
            }, 820);

            setTimeout(function () {
                s3.classList.remove('is-active');
                s3.classList.add('is-done');
                s3.querySelector('.step-state').textContent = 'DONE';
                depositForm.dataset.gatewayConfirmed = '1';
                depositForm.submit();
            }, 1250);
        });
    }

    // 7. Simulated Freelancer Instant Payout Withdrawal Controller
    const withdrawForm = document.getElementById('gatewayWithdrawForm');
    if (withdrawForm) {
        const tabs = withdrawForm.querySelectorAll('[data-wd-method]');
        const methodInput = withdrawForm.querySelector('input[name="payout_method"]');
        const amountInput = document.getElementById('gwWithdrawAmount');
        const destInput = document.getElementById('gwWithdrawDest');
        const destLabel = document.getElementById('gwWithdrawDestLabel');
        const maxBal = parseFloat(withdrawForm.getAttribute('data-max-balance') || '0');
        const receiptBox = document.getElementById('gwWithdrawReceipt');
        const submitBtn = document.getElementById('gwWithdrawSubmitBtn');
        const errorBox = document.getElementById('gwWithdrawError');
        const utcClock = document.getElementById('gwWithdrawUtcClock');

        function syncWithdrawLabel() {
            const val = parseFloat(amountInput.value);
            if (withdrawForm.dataset.gatewayConfirmed !== '1' && !submitBtn.disabled) {
                submitBtn.textContent = 'Withdraw ' + formatInrAmount(Number.isFinite(val) ? val : 0) + ' Now';
            }
        }

        function refreshUtcClock() {
            if (!utcClock) return;
            const d = new Date();
            utcClock.textContent = d.toISOString().slice(11, 19) + ' UTC';
        }
        refreshUtcClock();
        if (utcClock) {
            setInterval(refreshUtcClock, 1000);
        }

        amountInput.addEventListener('input', syncWithdrawLabel);
        syncWithdrawLabel();

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                const mode = tab.getAttribute('data-wd-method');
                methodInput.value = mode;
                tabs.forEach(function (t) { t.classList.toggle('is-active', t === tab); });
                if (mode === 'UPI') {
                    destLabel.textContent = 'Destination UPI ID';
                    destInput.placeholder = 'rohan@okicici';
                } else {
                    destLabel.textContent = 'Bank Account + IFSC';
                    destInput.placeholder = 'A/C 50100234881 · HDFC0000123';
                }
            });
        });

        withdrawForm.addEventListener('submit', function (event) {
            if (withdrawForm.dataset.gatewayConfirmed === '1') {
                return;
            }
            event.preventDefault();
            errorBox.style.display = 'none';

            const amt = parseFloat(amountInput.value);
            const dest = (destInput.value || '').trim();
            const amtPaise = Number.isFinite(amt) ? Math.round(amt * 100) : NaN;
            const maxPaise = Number.isFinite(maxBal) ? Math.round(maxBal * 100) : 0;
            if (!Number.isFinite(amtPaise) || amtPaise < 100 || amtPaise > maxPaise) {
                errorBox.textContent = 'Enter a withdrawal amount between ₹1.00 and your available balance (' + formatInrAmount(maxBal) + ').';
                errorBox.style.display = 'flex';
                return;
            }
            if (dest.length < 4) {
                errorBox.textContent = 'Enter a valid Destination UPI ID or Bank Account + IFSC.';
                errorBox.style.display = 'flex';
                return;
            }

            submitBtn.disabled = true;
            submitBtn.textContent = 'Settling Payout...';
            receiptBox.classList.remove('is-visible');

            const s1 = document.getElementById('gwWdStep1');
            const s2 = document.getElementById('gwWdStep2');
            const s3 = document.getElementById('gwWdStep3');
            [s1, s2, s3].forEach(function (s) {
                s.classList.remove('is-active', 'is-done');
                s.querySelector('.step-state').textContent = 'WAIT';
            });

            s1.classList.add('is-active');
            s1.querySelector('.step-state').textContent = 'LOCKED';

            setTimeout(function () {
                s1.classList.remove('is-active');
                s1.classList.add('is-done');
                s1.querySelector('.step-state').textContent = 'DONE';
                s2.classList.add('is-active');
                s2.querySelector('.step-state').textContent = 'DISPATCHING';
            }, 380);

            setTimeout(function () {
                s2.classList.remove('is-active');
                s2.classList.add('is-done');
                s2.querySelector('.step-state').textContent = 'DONE';
                s3.classList.add('is-active');
                s3.querySelector('.step-state').textContent = 'SETTLING';

                const simUtr = generatePreviewRef('UTR');
                receiptBox.textContent = 'Settled - ' + simUtr;
                receiptBox.classList.add('is-visible');
            }, 820);

            setTimeout(function () {
                s3.classList.remove('is-active');
                s3.classList.add('is-done');
                s3.querySelector('.step-state').textContent = 'DONE';
                withdrawForm.dataset.gatewayConfirmed = '1';
                withdrawForm.submit();
            }, 1250);
        });
    }

    // 7b. Auto-open targeted dispute details panel when navigated via #dispute-box-<id>
    if (window.location.hash && window.location.hash.startsWith('#dispute-box-')) {
        const disputeDetails = document.getElementById(window.location.hash.slice(1));
        if (disputeDetails && disputeDetails.tagName === 'DETAILS') {
            disputeDetails.open = true;
        }
    }

    // 8. Dispute split calculator & slider (Admin resolution form)
    const splitForm = document.getElementById('disputeResolveForm');
    if (splitForm) {
        const totalPaise = parseInt(splitForm.getAttribute('data-disputed-paise') || '0', 10);
        const decisionSelect = document.getElementById('resolveDecision');
        const decisionRadios = splitForm.querySelectorAll('input[name="decision"]');
        const radioRows = splitForm.querySelectorAll('[data-decision-row]');
        const flInput = document.getElementById('freelancerAmount');
        const clInput = document.getElementById('clientAmount');
        const slider = document.getElementById('splitRangeSlider');
        const flPctLabel = document.getElementById('splitPctFreelancer');
        const clPctLabel = document.getElementById('splitPctClient');
        const flBar = document.getElementById('splitBarFreelancer');
        const clBar = document.getElementById('splitBarClient');
        const parityBar = document.getElementById('splitParityBar');
        const splitPreview = document.getElementById('splitPreview');
        const submitBtn = document.getElementById('splitSubmitBtn');

        function toPaise(val) {
            const s = String(val || '').trim();
            if (!/^\d+(?:\.\d{1,2})?$/.test(s)) return NaN;
            const parts = s.split('.');
            return (parseInt(parts[0], 10) * 100) + parseInt((parts[1] || '').padEnd(2, '0'), 10);
        }

        function formatInr(paise) {
            const safe = Math.max(0, paise);
            const r = Math.floor(safe / 100);
            const p = String(safe % 100).padStart(2, '0');
            return '₹' + r.toLocaleString('en-IN') + '.' + p;
        }

        function paiseToDecimal(paise) {
            const safe = Math.max(0, paise);
            const r = Math.floor(safe / 100);
            const p = String(safe % 100).padStart(2, '0');
            return r + '.' + p;
        }

        function getActiveMode() {
            if (decisionRadios.length > 0) {
                for (let i = 0; i < decisionRadios.length; i++) {
                    if (decisionRadios[i].checked) return decisionRadios[i].value;
                }
            }
            return decisionSelect ? decisionSelect.value : 'FULL_PAYOUT';
        }

        function setActiveMode(mode) {
            decisionRadios.forEach(function (r) {
                r.checked = (r.value === mode);
            });
            if (decisionSelect) {
                decisionSelect.value = mode;
            }
            radioRows.forEach(function (row) {
                row.classList.toggle('is-active', row.getAttribute('data-decision-row') === mode);
            });
        }

        function updatePreview() {
            const fP = toPaise(flInput.value);
            const cP = toPaise(clInput.value);
            const valid = Number.isFinite(fP) && Number.isFinite(cP) && (fP + cP === totalPaise);
            const denom = Math.max(1, totalPaise);
            const safeFl = Number.isFinite(fP) ? Math.min(totalPaise, Math.max(0, fP)) : 0;
            const safeCl = totalPaise - safeFl;
            const flPct = ((safeFl / denom) * 100).toFixed(1);
            const clPct = (100 - parseFloat(flPct)).toFixed(1);

            if (slider) slider.value = String(safeFl);
            if (flPctLabel) flPctLabel.textContent = 'Freelancer: ' + flPct + '%';
            if (clPctLabel) clPctLabel.textContent = 'Client: ' + clPct + '%';
            if (flBar) {
                flBar.style.width = flPct + '%';
                flBar.style.borderRight = safeCl > 0 && safeFl > 0 ? '1.5px solid #141414' : 'none';
            }
            if (clBar) clBar.style.width = clPct + '%';

            if (parityBar) parityBar.classList.toggle('is-mismatch', !valid);
            if (submitBtn) submitBtn.disabled = !valid;

            if (splitPreview) {
                splitPreview.textContent = valid
                    ? 'SUM: ' + formatInr(fP + cP) + ' == DISPUTED ' + formatInr(totalPaise)
                    : 'MISMATCH: SUM ' + formatInr((Number.isFinite(fP) ? fP : 0) + (Number.isFinite(cP) ? cP : 0)) + ' != DISPUTED ' + formatInr(totalPaise);
            }
        }

        function syncDecision() {
            const mode = getActiveMode();
            setActiveMode(mode);
            if (mode === 'FULL_PAYOUT') {
                flInput.value = paiseToDecimal(totalPaise);
                clInput.value = '0.00';
                flInput.readOnly = true;
                clInput.readOnly = true;
            } else if (mode === 'FULL_REFUND') {
                flInput.value = '0.00';
                clInput.value = paiseToDecimal(totalPaise);
                flInput.readOnly = true;
                clInput.readOnly = true;
            } else {
                flInput.readOnly = false;
                clInput.readOnly = false;
                if (toPaise(flInput.value) === 0 || toPaise(clInput.value) === 0) {
                    const half = Math.floor(totalPaise / 2);
                    flInput.value = paiseToDecimal(half);
                    clInput.value = paiseToDecimal(totalPaise - half);
                }
            }
            updatePreview();
        }

        if (slider) {
            slider.addEventListener('input', function () {
                const fP = Math.min(totalPaise, Math.max(0, parseInt(slider.value || '0', 10)));
                if (getActiveMode() !== 'PARTIAL_SPLIT') {
                    setActiveMode('PARTIAL_SPLIT');
                    flInput.readOnly = false;
                    clInput.readOnly = false;
                }
                flInput.value = paiseToDecimal(fP);
                clInput.value = paiseToDecimal(totalPaise - fP);
                updatePreview();
            });
        }

        flInput.addEventListener('input', function () {
            if (getActiveMode() === 'PARTIAL_SPLIT') {
                const fP = toPaise(flInput.value);
                if (Number.isFinite(fP) && fP >= 0 && fP <= totalPaise) {
                    clInput.value = paiseToDecimal(totalPaise - fP);
                }
            }
            updatePreview();
        });

        clInput.addEventListener('input', function () {
            if (getActiveMode() === 'PARTIAL_SPLIT') {
                const cP = toPaise(clInput.value);
                if (Number.isFinite(cP) && cP >= 0 && cP <= totalPaise) {
                    flInput.value = paiseToDecimal(totalPaise - cP);
                }
            }
            updatePreview();
        });

        decisionRadios.forEach(function (radio) {
            radio.addEventListener('change', syncDecision);
        });
        if (decisionSelect) {
            decisionSelect.addEventListener('change', syncDecision);
        }
        syncDecision();
    }

    // 9. Ops Dispute Evidence File Label Indicator
    document.querySelectorAll('.js-ops-file-input').forEach(function (input) {
        input.addEventListener('change', function () {
            const label = input.closest('.ops-file-btn')?.querySelector('.js-ops-file-label');
            if (!label) return;
            const files = input.files;
            if (!files || files.length === 0) {
                label.textContent = 'Attach Evidence';
            } else if (files.length === 1) {
                label.textContent = files[0].name;
            } else {
                label.textContent = files.length + ' files attached';
            }
        });
    });
})();
