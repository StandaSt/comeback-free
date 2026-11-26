// Ovládání HR včetně bezpečné změny výběru souboru a předvyplnění názvu s pevnou koncovkou.
// Karta při změně ihned předává filtry dokumentů společné navigaci.
// Ukončení obnoví vztahy i společná přiřazení a předem ochrání jejich rozepsané změny.
// ŘP sk. B zpřístupní datum platnosti a vyžádá jeho vyplnění také po AJAX obnově karty.
// Pridani vztahu je samostatne; zanik prekryvajicich HPP vyzaduje souhlas s konkretnimi intervaly.
// Rozpracovaný přenos lze opakovat, u ukončení vztahu se více příloh uloží společně se změnou.
// Ovladani oblasti, vice MAIN a HR formularu; karta chrani neulozene zmeny a uklada portret pouze jako ctvercovy vyrez.
(() => {
    'use strict';

    // Delegace funguje i po AJAX vymene karty; rozbaleni pouze zobrazuje uz nactene podklady.
    document.addEventListener('click', event => {
        const button = event.target.closest?.('[data-hr-document-detail]');
        if (!button) return;
        const row = document.getElementById(button.getAttribute('aria-controls'));
        if (!row) return;
        const expanded = button.getAttribute('aria-expanded') !== 'true';
        row.hidden = !expanded;
        button.setAttribute('aria-expanded', String(expanded));
        button.querySelector('[aria-hidden]').textContent = expanded ? '▾' : '▸';
    });

    // Chovani HR modulu v prohlizeci.

    // Formatuje cesky telefon na tvar 123 456 789.
    const formatCzechPhone = (value) => {
        let digits = String(value || '').replace(/\D+/g, '');
        if (digits.length === 12 && digits.startsWith('420')) {
            digits = digits.slice(3);
        }
        if (digits.length === 14 && digits.startsWith('00420')) {
            digits = digits.slice(5);
        }
        digits = digits.slice(0, 9);
        return digits.replace(/(\d{3})(?=\d)/g, '$1 ').trim();
    };

    // Overi pocet hodin: jsou povoleny jen cele hodiny nebo pulhodiny v danem rozsahu.
    const validateWorkHours = (input, maximum) => {
        const value = input.value.replace(',', '.').replace(/[^\d.]/g, '');
        const parts = value.split('.');
        const hours = parts[0] || '';
        const decimal = (parts[1] || '').slice(0, 1);
        input.value = decimal === '' ? hours : `${hours}.${decimal === '5' ? '5' : '0'}`;

        if (input.value === '') {
            input.setCustomValidity('Zadejte počet hodin týdně.');
            return false;
        }
        const number = Number(input.value);
        if (number <= 0 || number > maximum) {
            input.setCustomValidity(`Zadejte počet hodin v rozsahu 0,5 až ${maximum}.`);
            return false;
        }
        input.setCustomValidity('');
        return true;
    };

    // Overi pouze syntaxi ceskeho rodneho cisla, ne jeho prirazeni konkretni osobe.
    const validateBirthNumber = (input) => {
        const value = input.value.trim();
        if (value === '') {
            input.setCustomValidity('');
            return true;
        }

        const number = value.replace(/[\s/]/g, '');
        if (!/^\d{9}(?:\d)?$/.test(number) || /^(\d)\1+$/.test(number)) {
            input.setCustomValidity('Zadejte platné rodné číslo ve tvaru YYMMDD/XXX(X).');
            return false;
        }

        const yearPart = Number(number.slice(0, 2));
        let month = Number(number.slice(2, 4));
        const day = Number(number.slice(4, 6));
        if (month >= 71 && month <= 82) {
            month -= 70;
        } else if (month >= 51 && month <= 62) {
            month -= 50;
        } else if (month >= 21 && month <= 32) {
            month -= 20;
        }
        const year = number.length === 10 && yearPart <= new Date().getFullYear() % 100 ? 2000 + yearPart : 1900 + yearPart;
        const date = new Date(year, month - 1, day);
        if (month < 1 || month > 12 || date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day) {
            input.setCustomValidity('Rodné číslo neobsahuje platné datum narození.');
            return false;
        }
        if (number.length === 10 && Number(number) % 11 !== 0) {
            input.setCustomValidity('Rodné číslo není dělitelné 11.');
            return false;
        }

        input.setCustomValidity('');
        return true;
    };

    // Inicializuje chovani HR prvku v predanem obsahu stranky.
    const initHr = (scope) => {
        const container = scope instanceof Element || scope instanceof Document ? scope : document;

        // Kazdy ciselnik ma vlastni vychozi hodnoty a vlastni ulozeni bez navigace cele stranky.
        container.querySelectorAll('[data-hr-catalog-block]').forEach((block) => {
            if (block.dataset.hrCatalogBound === '1') return;
            block.dataset.hrCatalogBound = '1';
            const edit = block.querySelector('[data-hr-catalog-edit]');
            const add = block.querySelector('[data-hr-catalog-add]');
            const save = block.querySelector('[data-hr-catalog-save]');
            const status = block.querySelector('[data-hr-catalog-status]');
            const baseline = new Map();
            let busy = false;
            // Porovnavame skutecne hodnoty, takze vraceni zmeny znovu skryje tlacitko.
            const values = (row) => ({
                id: Number(row.dataset.id),
                nazev: row.querySelector('[data-field="nazev"]').value,
                aktivni: row.querySelector('[data-field="aktivni"]').checked ? 1 : 0,
                id_role: Number(row.querySelector('[data-field="id_role"]')?.value || 0),
                zarazeni: row.querySelector('[data-field="zarazeni"]')?.value || null
            });
            const rows = () => Array.from(edit.querySelectorAll('[data-hr-catalog-row]'));
            rows().forEach((row) => baseline.set(Number(row.dataset.id), JSON.stringify(values(row))));
            const changes = () => rows().filter((row) => !row.querySelector('[data-field="nazev"]').disabled)
                .map(values).filter((value) => JSON.stringify(value) !== baseline.get(value.id));
            // Pro sirku se meri i rozepsany novy nazev a vsechny volitelne role.
            const resize = () => {
                const context = document.createElement('canvas').getContext('2d');
                if (!context) return;
                const names = Array.from(block.querySelectorAll('[data-field="nazev"],input[name="nazev"]'));
                context.font = getComputedStyle(names[0]).font;
                const nameWidth = Math.ceil(Math.max(...names.map((input) => context.measureText(input.value || input.placeholder || 'Název').width)) + 24);
                block.style.setProperty('--hr-catalog-name-width', `${nameWidth}px`);
                const role = block.querySelector('select');
                if (role) {
                    context.font = getComputedStyle(role).font;
                    const roleWidth = Math.ceil(Math.max(...Array.from(block.querySelectorAll('select option')).map((option) => context.measureText(option.textContent).width)) + 36);
                    block.style.setProperty('--hr-catalog-role-width', `${roleWidth}px`);
                }
            };
            const update = () => { save.hidden = changes().length === 0; resize(); };
            block.addEventListener('input', update);
            block.addEventListener('change', update);
            // Pouzije stavajici JSON protokol; druhy blok ani jeho hodnoty se neprekresluji.
            const submit = async (event, adding) => {
                event.preventDefault();
                event.stopPropagation();
                if (busy) return;
                const form = adding ? add : edit;
                if (!form.reportValidity()) return;
                const pending = changes();
                if (!adding && pending.length === 0) return;
                const body = new URLSearchParams(new FormData(form));
                body.set('catalog_async', '1');
                if (!adding) body.set('rows', JSON.stringify(pending));
                busy = true;
                const controls = Array.from(block.querySelectorAll('input,select,button')).filter((control) => !control.disabled);
                controls.forEach((control) => { control.disabled = true; });
                status.hidden = false; status.textContent = 'Ukládám…';
                try {
                    const response = await fetch(form.action, {method:'POST',credentials:'same-origin',headers:{'X-Comeback-Form':'1','Accept':'application/json'},body});
                    const result = await response.json();
                    if (!response.ok || result.success !== true || !Array.isArray(result.items)) throw new Error(result.message || 'Změny se nepodařilo uložit.');
                    result.items.forEach((item) => {
                        let row = rows().find((entry) => Number(entry.dataset.id) === Number(item.id));
                        if (!row) {
                            row = block.querySelector('[data-hr-catalog-template]').content.firstElementChild.cloneNode(true);
                            row.dataset.id = String(item.id);
                            edit.querySelector('[data-hr-catalog-rows]').append(row);
                        }
                        row.querySelector('[data-field="nazev"]').value = item.nazev;
                        row.querySelector('[data-field="aktivni"]').checked = Number(item.aktivni) === 1;
                        const role = row.querySelector('[data-field="id_role"]');
                        if (role) role.value = String(item.id_role);
                        const kind = row.querySelector('[data-field="zarazeni"]');
                        if (kind) kind.value = item.zarazeni || 'provozni';
                        baseline.set(Number(item.id), JSON.stringify(values(row)));
                    });
                    if (adding) add.reset();
                    status.textContent = result.message;
                } catch (error) {
                    // Chyba ponecha vsechny rozepsane hodnoty i puvodni porovnavaci stav.
                    status.textContent = error.message || 'Uložení selhalo. Zadané změny zůstaly zachované.';
                } finally {
                    controls.forEach((control) => { control.disabled = false; });
                    busy = false; update();
                }
            };
            edit.addEventListener('submit', (event) => submit(event, false));
            add.addEventListener('submit', (event) => submit(event, true));
            update();
        });

        // Prepnuti oblasti uklada jen stav; odmitnuti nebo chyba vrati posledni potvrzeny checkbox.
        container.querySelectorAll('[data-hr-region-state]').forEach((form) => {
            if (form.dataset.hrRegionBound === '1') return;
            form.dataset.hrRegionBound = '1';
            const input = form.querySelector('[name="aktivni"]');
            const status = form.querySelector('[data-hr-region-status]');
            form.addEventListener('submit', (event) => { event.preventDefault(); event.stopPropagation(); });
            input.addEventListener('change', async () => {
                if (input.disabled) return;
                const previous = input.defaultChecked;
                const body = new URLSearchParams(new FormData(form));
                input.disabled = true;
                status.hidden = false; status.textContent = 'Ukládám…';
                try {
                    const response = await fetch(form.action, {method:'POST',credentials:'same-origin',headers:{'X-Comeback-Form':'1','Accept':'application/json'},body});
                    const result = await response.json();
                    if (!response.ok || result.success !== true) throw new Error(result.message || 'Změnu se nepodařilo uložit.');
                    input.defaultChecked = input.checked;
                    status.textContent = result.message;
                    // Nabidka oblasti pobocek se upravi bez obnovy jejich rozepsanych dat.
                    const panel = form.closest('.hr_settings_grid');
                    panel.querySelectorAll('.hr_branch_region_choice select').forEach((select) => {
                        const option = Array.from(select.options).find((item) => item.value === form.dataset.regionId);
                        if (!input.checked && option) option.remove();
                        if (input.checked && !option) select.add(new Option(form.dataset.regionName, form.dataset.regionId));
                    });
                } catch (error) {
                    input.checked = previous;
                    status.textContent = error.message || 'Změnu se nepodařilo uložit.';
                } finally {
                    input.disabled = false;
                }
            });
        });

        // Mezinárodní číslo nekrátíme; při vložení celého čísla oddělíme skutečnou předvolbu.
        container.querySelectorAll('[data-phone-international]').forEach((field) => {
            if (field.dataset.hrPhoneBound === '1') return;
            field.dataset.hrPhoneBound = '1';
            const prefix = field.querySelector('[name="telefon_predvolba"]');
            const number = field.querySelector('[name="telefon"]');
            const codes = JSON.parse(field.dataset.phoneShortPrefixes);
            // České mezery doplníme jen u již krátkého vstupu; delší číslo nikdy neořízneme.
            const formatNational = () => {
                if (prefix.value.trim() === '+420' && /^[\d\s]*$/.test(number.value) && number.value.replace(/\D/g, '').length <= 9) {
                    number.value = formatCzechPhone(number.value);
                }
            };
            formatNational();
            prefix.addEventListener('input', formatNational);
            number.addEventListener('input', () => {
                let full = number.value.trim().replace(/[\s().-]+/g, '');
                if (full.startsWith('00')) full = '+' + full.slice(2);
                if (!/^\+\d{5,}$/.test(full)) { formatNational(); return; }
                const digits = full.slice(1);
                const code = codes.find(value => digits.startsWith(value)) || digits.slice(0, 3);
                prefix.value = '+' + code;
                number.value = digits.slice(code.length);
                formatNational();
                // Programová změna předvolby musí být součástí sledování neuložených změn.
                prefix.dispatchEvent(new Event('input', {bubbles: true}));
            });
        });

        container.querySelectorAll('[data-phone-cz]').forEach((input) => {
            if (input.dataset.hrPhoneBound === '1') {
                return;
            }
            input.dataset.hrPhoneBound = '1';
            input.value = formatCzechPhone(input.value);
            input.addEventListener('input', () => {
                input.value = formatCzechPhone(input.value);
            });
        });

        container.querySelectorAll('[data-photo-input]').forEach((input) => {
            if (input.dataset.hrPhotoBound === '1') {
                return;
            }
            input.dataset.hrPhotoBound = '1';

            const form = input.closest('form');
            const row = input.closest('.hr_new_employee_photo_row');
            const preview = row?.querySelector('[data-photo-preview]');
            const image = preview?.querySelector('img');
            const cropOpen = row?.querySelector('[data-photo-crop-open]');
            const dialog = form?.closest('.hr_panel')?.querySelector('[data-photo-crop-dialog]');
            const cropSurface = dialog?.querySelector('[data-photo-crop-surface]');
            const cropImage = dialog?.querySelector('[data-photo-crop-image]');
            const selection = dialog?.querySelector('[data-photo-crop-selection]');
            const cropApply = dialog?.querySelector('[data-photo-crop-apply]');
            const cropCancel = dialog?.querySelector('[data-photo-crop-cancel]');
            const savePortrait = form?.hasAttribute('data-photo-square');
            if (!preview || !image || !cropOpen || !dialog || !cropSurface || !cropImage || !selection || !cropApply || !cropCancel) {
                return;
            }

            let selectedFile = null;
            let cropUrl = '';
            let selecting = null;
            let cropReady = false;
            let cropGeneration = 0;

            const showPreview = (file) => {
                const previousUrl = image.dataset.previewUrl;
                if (previousUrl) {
                    URL.revokeObjectURL(previousUrl);
                    delete image.dataset.previewUrl;
                }

                const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
                if (!file || !allowedTypes.includes(file.type)) {
                    image.removeAttribute('src');
                    preview.hidden = true;
                    cropOpen.disabled = true;
                    cropOpen.classList.remove('is-visible');
                    input.setCustomValidity(file ? 'Fotografie musí být JPEG, PNG nebo WebP.' : '');
                    return;
                }

                input.setCustomValidity('');
                const previewUrl = URL.createObjectURL(file);
                image.src = previewUrl;
                image.dataset.previewUrl = previewUrl;
                preview.hidden = false;
                cropOpen.disabled = false;
                cropOpen.classList.add('is-visible');
            };

            const setSelection = (left, top, width, height) => {
                const box = cropImage.getBoundingClientRect();
                const safeLeft = Math.max(0, Math.min(left, box.width - 1));
                const safeTop = Math.max(0, Math.min(top, box.height - 1));
                const safeWidth = Math.max(1, Math.min(width, box.width - safeLeft));
                const safeHeight = Math.max(1, Math.min(height, box.height - safeTop));
                selection.style.left = `${safeLeft}px`;
                selection.style.top = `${safeTop}px`;
                selection.style.width = `${safeWidth}px`;
                selection.style.height = `${safeHeight}px`;
            };

            const startSelection = () => {
                const box = cropImage.getBoundingClientRect();
                const size = Math.min(box.width, box.height) * .7;
                setSelection((box.width - size) / 2, (box.height - size) / 2, size, size);
                cropApply.disabled = false;
            };

            const closeCropDialog = (applied = false) => {
                // Zrušený dialog nesmí později odeslat výřez z již rozběhnutého canvas.toBlob.
                cropGeneration++;
                if (dialog.open) {
                    dialog.close();
                }
                if (cropUrl) {
                    URL.revokeObjectURL(cropUrl);
                    cropUrl = '';
                }
                cropImage.removeAttribute('src');
                selecting = null;
                if (savePortrait && !applied) {
                    selectedFile = null;
                    input.value = '';
                    cropReady = false;
                    showPreview(null);
                }
            };

            input.addEventListener('change', () => {
                selectedFile = input.files?.[0] ?? null;
                cropReady = false;
                showPreview(selectedFile);
                // Na kartě musí výběr vždy předcházet odeslání; původní soubor zůstane jen v prohlížeči.
                if (savePortrait && selectedFile && input.validity.valid) cropOpen.click();
            });
            row.querySelector('[data-photo-choose]')?.addEventListener('click', () => input.click());
            if (savePortrait) form.addEventListener('submit', (event) => {
                if (!cropReady) { event.preventDefault(); event.stopPropagation(); }
            });

            cropOpen.addEventListener('click', () => {
                if (!selectedFile) {
                    return;
                }
                if (cropUrl) {
                    URL.revokeObjectURL(cropUrl);
                }
                cropUrl = URL.createObjectURL(selectedFile);
                cropGeneration++;
                cropApply.disabled = true;
                cropImage.src = cropUrl;
                dialog.showModal();
            });

            cropImage.addEventListener('load', startSelection);
            cropCancel.addEventListener('click', () => closeCropDialog());
            cropImage.addEventListener('error', () => {
                closeCropDialog();
                window.alert('Obrázek se nepodařilo načíst. Vyberte jinou fotografii.');
            });
            dialog.addEventListener('cancel', (event) => {
                event.preventDefault();
                closeCropDialog();
            });

            cropSurface.addEventListener('pointerdown', (event) => {
                const box = cropImage.getBoundingClientRect();
                const x = Math.max(0, Math.min(event.clientX - box.left, box.width));
                const y = Math.max(0, Math.min(event.clientY - box.top, box.height));
                selecting = { x, y };
                cropSurface.setPointerCapture(event.pointerId);
                setSelection(x, y, 1, 1);
            });

            cropSurface.addEventListener('pointermove', (event) => {
                if (!selecting) {
                    return;
                }
                const box = cropImage.getBoundingClientRect();
                const x = Math.max(0, Math.min(event.clientX - box.left, box.width));
                const y = Math.max(0, Math.min(event.clientY - box.top, box.height));
                // Všechny směry tažení zachovají čtverec a jeho hranice uvnitř obrázku.
                const dx = x - selecting.x;
                const dy = y - selecting.y;
                const size = Math.max(1, Math.min(Math.max(Math.abs(dx), Math.abs(dy)),
                    dx < 0 ? selecting.x : box.width - selecting.x,
                    dy < 0 ? selecting.y : box.height - selecting.y));
                setSelection(dx < 0 ? selecting.x - size : selecting.x, dy < 0 ? selecting.y - size : selecting.y, size, size);
            });

            cropSurface.addEventListener('pointerup', () => {
                selecting = null;
            });

            cropApply.addEventListener('click', () => {
                const imageBox = cropImage.getBoundingClientRect();
                const selectionBox = selection.getBoundingClientRect();
                const scaleX = cropImage.naturalWidth / imageBox.width;
                const scaleY = cropImage.naturalHeight / imageBox.height;
                const sourceX = Math.round((selectionBox.left - imageBox.left) * scaleX);
                const sourceY = Math.round((selectionBox.top - imageBox.top) * scaleY);
                const sourceWidth = Math.min(Math.round(selectionBox.width * scaleX), Math.round(selectionBox.height * scaleY), cropImage.naturalWidth-sourceX, cropImage.naturalHeight-sourceY);
                const sourceHeight = sourceWidth;
                if (sourceWidth < 1 || sourceHeight < 1) {
                    return;
                }

                const targetScale = Math.min(1, 1200 / Math.max(sourceWidth, sourceHeight));
                const canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(sourceWidth * targetScale));
                canvas.height = Math.max(1, Math.round(sourceHeight * targetScale));
                const context = canvas.getContext('2d');
                if (!context) {
                    return;
                }
                context.drawImage(cropImage, sourceX, sourceY, sourceWidth, sourceHeight, 0, 0, canvas.width, canvas.height);
                cropApply.disabled = true;
                const generation = cropGeneration;
                canvas.toBlob((blob) => {
                    if (generation !== cropGeneration || !dialog.open) return;
                    cropApply.disabled = false;
                    if (!blob) {
                        return;
                    }
                    const croppedFile = new File([blob], 'fotografie-vyrez.jpg', { type: 'image/jpeg' });
                    const transfer = new DataTransfer();
                    transfer.items.add(croppedFile);
                    input.files = transfer.files;
                    selectedFile = croppedFile;
                    cropReady = true;
                    showPreview(croppedFile);
                    closeCropDialog(true);
                    if (savePortrait) form.requestSubmit();
                }, 'image/jpeg', .9);
            });
        });

        container.querySelectorAll('[data-birth-number]').forEach((input) => {
            if (input.dataset.hrBirthNumberBound === '1') {
                return;
            }
            input.dataset.hrBirthNumberBound = '1';
            validateBirthNumber(input);
            input.addEventListener('input', () => validateBirthNumber(input));
            input.addEventListener('blur', () => validateBirthNumber(input));
        });

        // MAIN nabizi sjednoceni oblasti a jednotlivych pobocek; pobocka nikdy sama nezaskrtne oblast.
        container.querySelectorAll('[data-hr-places]').forEach(form => {
            if (form.dataset.hrPlacesBound === '1') return;
            form.dataset.hrPlacesBound = '1';
            const sync = () => {
                if (form.hasAttribute('data-hr-new-person')) {
                    const manager = form.querySelector('[name="id_funkce"]')?.selectedOptions[0]?.dataset.kind === 'manazerske';
                    form.querySelector('[data-hr-main-choices]').disabled = manager;
                    form.querySelector('[name="id_slot"]').disabled = manager;
                }
                const regions = new Set(Array.from(form.querySelectorAll('[name="id_oblast_prace[]"]:checked'), input => input.value));
                const branches = new Set(Array.from(form.querySelectorAll('[name="id_pob[]"]:checked'), input => input.value));
                form.querySelectorAll('[data-hr-main-choice]').forEach(label => {
                    const input = label.querySelector('input');
                    const covered = branches.has(input.value) ||
                        input.dataset.hrRegions.split(',').some(id => regions.has(id));
                    // Jiz vybrana chybna MAIN zustava viditelna, aby ji uzivatel mohl vedome odebrat.
                    label.hidden = !covered && !input.checked;
                    input.disabled = !covered && !input.checked;
                    input.setCustomValidity(!covered && input.checked ? 'MAIN musí patřit do místa výkonu práce.' : '');
                });
            };
            form.addEventListener('change', sync);
            sync();
        });

        // Stary vyber pri zakladani karty zustava do inicializace noveho formulare oddeleny.
        container.querySelectorAll('[data-hr-branch-list]').forEach((list) => {
            if (list.dataset.hrBound === '1') return;
            const main = list.closest('form')?.querySelector('[data-hr-selected-main]');
            if (!main) return;
            list.dataset.hrBound = '1';
            // Obnova nabidky zachova existujici volbu, ale nikdy neurcuje MAIN automaticky.
            const sync = () => {
                const previous = main.value;
                const selected = [...list.querySelectorAll('input:checked')];
                const optional = main.dataset.hrMainOptional === '1';
                main.replaceChildren(new Option('Vyberte', ''));
                if (optional) main.add(new Option('Bez hlavní pobočky', '0'));
                selected.forEach(input => main.add(new Option(input.dataset.hrBranchName, input.value)));
                main.value = (optional && previous === '0') || selected.some(input => input.value === previous) ? previous : '';
            };
            list.addEventListener('change', sync);
            sync();
        });
        // Historie nema vliv na rozpracovany formular a neodesila zadna data.
        container.querySelectorAll('[data-hr-history-toggle]').forEach((button) => {
            if (button.dataset.hrBound === '1') return;
            const panel = container.querySelector('[data-hr-branch-history]');
            if (!panel) return;
            button.dataset.hrBound = '1';
            button.addEventListener('click', () => {
                panel.hidden = !panel.hidden;
                button.setAttribute('aria-expanded', String(!panel.hidden));
                button.textContent = panel.hidden ? 'Zobrazit historii poboček uživatele' : 'Skrýt historii poboček uživatele';
            });
        });

        container.querySelectorAll('[data-hr-branch-picker]').forEach((picker) => {
            if (picker.dataset.hrBranchBound === '1') {
                return;
            }
            picker.dataset.hrBranchBound = '1';

            const form = picker.closest('form');
            const toggle = picker.querySelector('[data-hr-branch-toggle]');
            const panel = picker.querySelector('[data-hr-branch-panel]');
            const branchInputs = [...picker.querySelectorAll('[data-hr-branch-option]')];
            const mainBranch = form?.querySelector('[data-hr-main-branch]');
            if (!form || !toggle || !panel || !mainBranch || branchInputs.length === 0) {
                return;
            }

            const updateBranches = () => {
                const selected = branchInputs.filter((input) => input.checked);
                branchInputs[0].required = selected.length === 0;
                const previousMain = mainBranch.value;
                mainBranch.replaceChildren();

                if (selected.length === 0) {
                    mainBranch.disabled = true;
                    mainBranch.add(new Option('Nejprve vyberte pobočky', ''));
                    toggle.textContent = 'Vyberte pobočky';
                    return;
                }

                mainBranch.disabled = false;
                mainBranch.add(new Option('Vyberte', ''));
                selected.forEach((input) => {
                    mainBranch.add(new Option(input.dataset.hrBranchName || '', input.value));
                });
                mainBranch.value = selected.some((input) => input.value === previousMain) ? previousMain : selected[0].value;

                const names = selected.map((input) => input.dataset.hrBranchName || '');
                toggle.textContent = names.length <= 2 ? names.join(', ') : `${names.slice(0, 2).join(', ')} +${names.length - 2}`;
            };

            toggle.addEventListener('click', () => {
                panel.hidden = !panel.hidden;
            });
            branchInputs.forEach((input) => input.addEventListener('change', updateBranches));
            form.addEventListener('submit', () => {
                if (branchInputs.every((input) => !input.checked)) {
                    branchInputs[0].required = true;
                }
            });
            updateBranches();
        });

        container.querySelectorAll('[data-hr-work-relation-form]').forEach((form) => {
            if (form.dataset.hrWorkRelationBound === '1') {
                return;
            }
            form.dataset.hrWorkRelationBound = '1';

            const type = form.querySelector('[data-hr-work-relation-type]');
            const workload = form.querySelector('[data-hr-workload-kind]');
            const hours = form.querySelector('[data-hr-workload-hours]');
            const salaryType = form.querySelector('[data-hr-salary-type]');
            const salaryAmount = form.querySelector('[data-hr-salary-amount]');
            const salaryLabel = form.querySelector('[data-hr-salary-label]');
            const workloadParts = form.querySelectorAll('[data-hr-workload-kind-heading], [data-hr-workload-kind-cell]');
            const hoursParts = form.querySelectorAll('[data-hr-workload-hours-heading], [data-hr-workload-hours-cell]');
            const dppParts = form.querySelectorAll('[data-hr-workload-dpp-heading], [data-hr-workload-dpp-cell]');
            if (!type || !workload || !hours) {
                return;
            }

            // Dohody se navzajem neukoncuji. Souhlas s nahrazenim HPP neplati po zmene intervalu.
            const confirmation=form.querySelector('[data-hr-hpp-confirm]');
            const consent=confirmation?.querySelector('input');
            const conflictIds=form.querySelector('[data-hr-hpp-ids]');
            const start=form.elements.namedItem('datum_nastupu');
            const isoDate=value => {
                const match=String(value).trim().match(/^(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})$/);
                return match ? match[3]+'-'+match[2].padStart(2,'0')+'-'+match[1].padStart(2,'0') : '';
            };
            const updateHpp=() => {
                if (!confirmation || !consent || !conflictIds) return;
                const hppRelations=JSON.parse(form.dataset.hrHppRelations || '[]');
                const date=isoDate(start.value);
                const conflicts=type.value===form.dataset.hrWorkTypeHpp && date ? hppRelations
                    .filter(row => (!row.datum_ukonceni || row.datum_ukonceni>=date)
                        && (!form.dataset.hrRelationEnd || row.datum_nastupu<=form.dataset.hrRelationEnd))
                    .sort((a,b)=>Number(a.id_pracovni_vztah)-Number(b.id_pracovni_vztah)) : [];
                const fingerprint=conflicts.map(row=>row.id_pracovni_vztah+':'+row.datum_nastupu+':'+(row.datum_ukonceni || '')).join('|');
                const consentKey=date+'|'+fingerprint;
                if (confirmation.dataset.consentKey!==consentKey) consent.checked=false;
                confirmation.dataset.consentKey=consentKey;
                conflictIds.value=fingerprint;
                confirmation.hidden=conflicts.length===0;
                consent.disabled=conflicts.length===0;
                consent.required=conflicts.length>0;
                const format=value=>value.split('-').reverse().join('.');
                const end=new Date(date+'T12:00:00'); end.setDate(end.getDate()-1);
                const previous=Number.isNaN(end.valueOf()) ? '' : end.toLocaleDateString('cs-CZ');
                const details=conflicts.map(row=>'HPP od '+format(row.datum_nastupu)+(row.datum_nastupu>=date
                    ? ' bude zrušen' : ' bude ukončen k '+previous));
                confirmation.querySelector('[data-hr-hpp-warning]').textContent='Potvrzuji nahrazení HPP: '+details.join('; ')+'.';
            };
            type.addEventListener('change',updateHpp);
            start.addEventListener('input',updateHpp);
            start.addEventListener('change',updateHpp);
            form.addEventListener('submit',updateHpp);
            updateHpp();

            const setHidden = (items, hidden) => items.forEach((item) => { item.hidden = hidden; });
            const hpp = form.dataset.hrWorkTypeHpp;
            const dpp = form.dataset.hrWorkTypeDpp;
            const dpc = form.dataset.hrWorkTypeDpc;

            // Prepne popisek castky podle hodinove nebo fixni mzdy.
            const updateSalary = () => {
                if (!salaryType || !salaryLabel) {
                    return;
                }
                salaryLabel.textContent = salaryType.value === '2' ? 'Částka Kč / měsíc' : 'Částka Kč / hodinu';
            };

            // Prepne vstupy podle zvoleneho typu pracovniho vztahu.
            const updateWorkload = () => {
                const typeId = type.value;
                const isHpp = typeId === hpp;
                const isDpc = typeId === dpc;
                const isDpp = typeId === dpp;
                const isUnspecified = typeId === '';
                setHidden(workloadParts, !(isHpp || isUnspecified));
                setHidden(hoursParts, isDpp);
                setHidden(dppParts, !isDpp);

                if (isUnspecified) {
                    workload.disabled = false;
                    hours.value = '';
                    hours.disabled = true;
                    hours.required = false;
                    hours.setCustomValidity('');
                    return;
                }

                if (isDpp) {
                    workload.disabled = true;
                    hours.disabled = true;
                    hours.required = false;
                    hours.value = '';
                    hours.setCustomValidity('');
                    return;
                }

                workload.value = isDpc ? '0' : workload.value;
                workload.disabled = !isHpp;
                hours.disabled = false;
                hours.required = true;

                if (isHpp && workload.value !== '0') {
                    const fixedHours = { 1: '40', 2: '20', 4: '10' };
                    hours.value = fixedHours[workload.value] || '';
                    hours.disabled = true;
                    hours.required = false;
                    hours.setCustomValidity('');
                    return;
                }

                if (isDpc && hours.value === '') {
                    hours.value = '20';
                }
                validateWorkHours(hours, isDpc ? 60 : 99.5);
            };

            type.addEventListener('change', updateWorkload);
            workload.addEventListener('change', updateWorkload);
            if (salaryType) {
                salaryType.addEventListener('change', updateSalary);
            }
            if (salaryAmount) {
                salaryAmount.addEventListener('input', () => {
                    salaryAmount.value = salaryAmount.value.replace(/\D+/g, '');
                    salaryAmount.setCustomValidity(salaryAmount.value === '' || Number(salaryAmount.value) <= 0 ? 'Zadejte částku mzdy v celých Kč.' : '');
                });
            }
            hours.addEventListener('input', () => {
                if (!hours.disabled) {
                    validateWorkHours(hours, type.value === dpc ? 60 : 99.5);
                }
            });
            hours.addEventListener('blur', () => {
                if (!hours.disabled) {
                    validateWorkHours(hours, type.value === dpc ? 60 : 99.5);
                }
            });
            form.addEventListener('submit', (event) => {
                updateWorkload();
                if (!hours.disabled && !validateWorkHours(hours, type.value === dpc ? 60 : 99.5)) {
                    event.preventDefault();
                    hours.reportValidity();
                }
            });
            updateWorkload();
            updateSalary();
        });

        if (typeof window.CB_DATE_INPUT_INIT === 'function') {
            window.CB_DATE_INPUT_INIT(container);
        }

        container.querySelectorAll('[data-slot-select]').forEach((select) => {
            if (select.dataset.hrSlotBound === '1') {
                return;
            }
            select.dataset.hrSlotBound = '1';

            const input = select.closest('.hr_slot_choice')?.querySelector('[data-slot-other]');
            if (!input) {
                return;
            }

            const updateOtherSlot = () => {
                const active = select.value === '__jine__';
                input.disabled = !active;
                input.required = active;
                if (!active) {
                    input.value = '';
                }
            };

            updateOtherSlot();
            select.addEventListener('change', updateOtherSlot);
        });

        container.querySelectorAll('[data-hr_request_form]').forEach((form) => {
            if (form.dataset.hrRequestBound === '1') {
                return;
            }
            form.dataset.hrRequestBound = '1';

            const slot = form.querySelector('[data-hr-request-slot]');
            const submit = form.querySelector('.hr_request_submit');
            if (!slot || !submit) {
                return;
            }

            const updateRequestSubmit = () => {
                submit.classList.toggle('hr_request_submit_active', slot.value !== '');
            };

            updateRequestSubmit();
            slot.addEventListener('change', updateRequestSubmit);
        });

        container.querySelectorAll('[data-hr-vd-action-form]').forEach((form) => {
            if (form.dataset.hrVdActionBound === '1') {
                return;
            }
            form.dataset.hrVdActionBound = '1';

            const type = form.querySelector('[data-hr-vd-action-type]');
            const result = form.querySelector('[data-hr-vd-action-result]');
            const term = form.querySelector('[data-hr-vd-term]');
            const date = form.querySelector('[data-hr-vd-term-date]');
            const time = form.querySelector('[data-hr-vd-term-time]');
            const hour = form.querySelector('[data-hr-vd-term-hour]');
            const minute = form.querySelector('[data-hr-vd-term-minute]');
            const timeWrap = form.querySelector('[data-hr-vd-term-time-wrap]');
            const agreedStart = form.querySelector('[data-hr-vd-domluveny-nastup]');
            const agreedInputs = Array.from(form.querySelectorAll('[data-hr-vd-podminka]'));
            const agreedRequiredInputs = Array.from(form.querySelectorAll('[data-hr-vd-podminka-required]'));
            const agreedAreas = Array.from(form.querySelectorAll('[data-hr-vd-oblast]'));
            const source = form.querySelector('[data-hr-vd-action-results]');
            if (!type || !result || !term || !date || !time || !hour || !minute || !timeWrap || !agreedStart || !source) {
                return;
            }

            let rows = [];
            try {
                rows = JSON.parse(source.textContent || '[]');
            } catch (error) {
                rows = [];
            }

            const syncTime = () => {
                time.value = `${hour.value}:${minute.value}`;
            };

            const syncAgreedAreas = (isAgreedStart) => {
                const hasCheckedArea = agreedAreas.some((input) => input.checked);
                agreedAreas.forEach((input, index) => {
                    input.required = Boolean(isAgreedStart && !hasCheckedArea && index === 0);
                });
            };

            const updateTerm = () => {
                const selected = rows.find((row) => String(row.id_vd_akce_vysledek) === result.value);
                const needsDate = selected && Number(selected.vyzaduje_termin_date) === 1;
                const needsTime = selected && Number(selected.vyzaduje_termin_time) === 1;
                const isAgreedStart = selected && Number(selected.id_cilovy_vd_stav) === 24;
                term.hidden = !needsDate;
                agreedStart.hidden = !isAgreedStart;
                agreedRequiredInputs.forEach((input) => {
                    input.required = Boolean(isAgreedStart);
                });
                if (!isAgreedStart) {
                    agreedInputs.forEach((input) => {
                        if (input instanceof HTMLInputElement && (input.type === 'checkbox' || input.type === 'radio')) {
                            input.checked = false;
                        } else {
                            input.value = '';
                        }
                    });
                }
                syncAgreedAreas(isAgreedStart);
                date.required = Boolean(needsDate);
                time.required = Boolean(needsTime);
                timeWrap.hidden = !needsDate;
                if (needsTime && time.value === '') {
                    hour.value = '8';
                    minute.value = '00';
                    syncTime();
                }
                if (!needsDate) {
                    date.value = '';
                    time.value = '';
                    hour.value = '8';
                    minute.value = '00';
                }
            };

            const updateResults = () => {
                const typeId = type.value;
                result.replaceChildren();
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = typeId === '' ? 'Nejprve vyberte akci' : 'Vyberte';
                result.append(placeholder);

                rows.filter((row) => String(row.id_vd_akce_typ) === typeId).forEach((row) => {
                    const option = document.createElement('option');
                    option.value = String(row.id_vd_akce_vysledek);
                    option.textContent = row.vysledek;
                    result.append(option);
                });
                result.disabled = typeId === '';
                updateTerm();
            };

            type.addEventListener('change', updateResults);
            result.addEventListener('change', updateTerm);
            agreedAreas.forEach((input) => {
                input.addEventListener('change', () => syncAgreedAreas(!agreedStart.hidden));
            });
            hour.addEventListener('change', syncTime);
            minute.addEventListener('change', syncTime);
            updateResults();
        });
    };

    // Vychozi hodnoty vznikaji az po normalizaci telefonu, dat a zavislych poli.
    const employeeForms = new WeakMap();
    const employeeDocumentTransfers = new WeakMap();
    const employeeSaveDisabled = new WeakMap();
    let employeeSaving = false;

    // Identitu formulare urcuje stabilni ID, nikoli poradi jeho bloku na strance.
    const employeeCard = () => document.querySelector('.pp[data-module="hr"][data-page="zamestnanec"]');
    const editableForms = (card) => [...(card?.querySelectorAll('form[data-hr-employee-form][method="post"]') || [])];

    // Porovnani zahrnuje i externi pole osobniho cisla a soubory, ale nikoli technicke hidden vstupy.
    const employeeValues = (form) => JSON.stringify([...form.elements]
        .filter(field => field.name && !['hidden', 'submit', 'button', 'fieldset'].includes(field.type))
        .map(field => [field.name, field.type,
            field.type === 'file' ? [...field.files].map(file => [file.name, file.size, file.lastModified]) :
            ['checkbox', 'radio'].includes(field.type) ? field.checked :
            field.multiple ? [...field.selectedOptions].map(option => option.value) : field.value]));

    // Tlacitko patri formulari pres atribut form, proto funguje i v zahlavi mimo samotny formular.
    const employeeChanged = (form) => employeeForms.has(form) && employeeValues(form) !== employeeForms.get(form);
    const syncEmployeeSave = (form) => {
        const changed = employeeChanged(form);
        // Tlacitko stale zabira stejne misto; puvodni serverovy zakaz ulozeni zustava zachovan.
        [...form.elements].filter(field => field.type === 'submit').forEach(button => {
            if (!employeeSaveDisabled.has(button)) employeeSaveDisabled.set(button, button.disabled);
            button.classList.toggle('hr_employee_save_idle', !changed);
            // Skryté uložení dokumentu nesmí odeslat formulář klávesou Enter před výběrem souboru.
            const waitingForDocument = button.hasAttribute('data-hr-document-save') && button.hidden;
            button.disabled = employeeSaveDisabled.get(button) || !changed || waitingForDocument || form.hasAttribute('aria-busy');
        });
    };
    // Datum je povinné pouze pro skupinu B; jeho hodnota zůstává při přepínání rozepsaná.
    const syncEmployeeLicense = (form) => {
        const checkbox = form.querySelector('[data-hr-license-b]');
        const date = form.querySelector('[data-hr-license-date]');
        if (!checkbox || !date) return;
        date.disabled = !checkbox.checked;
        date.required = checkbox.checked;
    };
    const initEmployeeForms = (scope) => {
        editableForms(scope).forEach(form => {
            syncEmployeeLicense(form);
            if (!employeeForms.has(form)) employeeForms.set(form, employeeValues(form));
            syncEmployeeSave(form);
            const card = form.closest('.pp');
            if (card.dataset.hrEmployeeSubmitBound !== '1') {
                card.dataset.hrEmployeeSubmitBound = '1';
                card.addEventListener('submit', submitEmployeeForm);
            }
        });
    };

    // Vysledek patri k ukladane casti, aby chyba nezustala mimo vyrez u zahlavi cele karty.
    const employeeNotice = (card, key, message, success, panelId) => {
        card.querySelectorAll(':scope > .hr_notice, [data-hr-employee-notice]').forEach(notice => notice.remove());
        const notice = document.createElement('div');
        notice.className = `hr_notice ${success ? 'hr_success' : 'hr_error'}`;
        notice.setAttribute('role', 'status');
        notice.setAttribute('data-hr-employee-notice', '1');
        notice.textContent = message;
        const block = card.querySelector(`[data-hr-employee-block="${key}"]`);
        // U příloh najdeme konkrétní panel i po obnově společného obalu dokumentů.
        const panel = panelId && block?.querySelector('#' + panelId);
        const header = (panel || block)?.querySelector('.hr_panel_header');
        if (header) header.after(notice);
        else if (block) block.prepend(notice);
        else card.querySelector('.pp_header').after(notice);
        return notice;
    };

    // Obnovi ulozeny blok a zavisle casti; ostatni rozepsane formulare zustavaji stejnymi DOM uzly.
    const refreshEmployeeBlock = (card, nextCard, form) => {
        const key = form.dataset.hrEmployeeForm;
        const keys = key === 'termination' ? ['relation-picker', 'relation', 'relation-add', 'interruption', 'termination', 'slot', 'function', 'branches'] :
            ['relation','relation-add'].includes(key) ? ['relation-picker', 'relation', 'relation-add', 'interruption', 'termination'] :
            (key === 'function' || key === 'slot') ? ['slot', 'function', 'branches'] : [key];
        keys.forEach(blockKey => {
            const selector = `[data-hr-employee-block="${blockKey}"]`;
            const current = card.querySelector(selector);
            const next = nextCard.querySelector(selector);
            if (!current) {
                if (next && ['interruption','termination'].includes(blockKey)) {
                    const anchor=blockKey==='termination'
                        ? card.querySelector('[data-hr-employee-block="interruption"]') || card.querySelector('[data-hr-employee-block="relation-add"]')
                        : card.querySelector('[data-hr-employee-block="relation-add"]');
                    anchor?.after(next);
                }
                return;
            }
            if (!next) {
                // Po posledním vztahu přirozeně zmizí také přerušení; nejde o chybu obnovení.
                if (blockKey !== 'termination' && !(key === 'termination' && blockKey === 'interruption')) throw new Error('Obnovená karta nemá požadovaný blok.');
                current.remove();
                return;
            }
            editableForms(current).filter(other => other !== form && employeeChanged(other)).forEach(other => {
                const replacement = next.querySelector(`#${other.id}`);
                if (!replacement) throw new Error('Rozpracovaný formulář nelze bezpečně zachovat.');
                other.dataset.hrHppRelations=replacement.dataset.hrHppRelations || '[]';
                other.dataset.hrRelationEnd=replacement.dataset.hrRelationEnd || '';
                // Novy pracovni vztah musi prevzit i rozepsane preruseni; hodnoty uzivatele nemenime.
                replacement.querySelectorAll('input[type="hidden"]').forEach(hidden => {
                    const field = other.elements.namedItem(hidden.name);
                    if (field instanceof HTMLInputElement) field.value = hidden.value;
                });
                // Zmena funkce upravi dostupnost volby bez MAIN i v rozpracovanych pobockach.
                const main = other.querySelector('[data-hr-selected-main]');
                const nextMain = replacement.querySelector('[data-hr-selected-main]');
                if (main && nextMain) main.dataset.hrMainOptional = nextMain.dataset.hrMainOptional;
                // Správa typů může obnovit nabídku, ale nesmí zrušit už vybrané soubory ani rozepsané názvy.
                if (blockKey === 'documents') {
                    const type = other.querySelector('select[name="id_dokument_typ"]');
                    const nextType = replacement.querySelector('select[name="id_dokument_typ"]');
                    if (type && nextType) {
                        const selected = type.value;
                        type.replaceChildren(...nextType.options);
                        type.value = Array.from(type.options).some(option => option.value === selected) ? selected : '';
                    }
                    const open = other.closest('details');
                    const nextOpen = replacement.closest('details');
                    if (open?.open && nextOpen) nextOpen.open = true;
                }
                replacement.replaceWith(other);
                // Externi tlacitko je soucasti zachovaneho formulare a nesmi ztratit stav disabled.
                current.querySelectorAll(`[form="${other.id}"]`).forEach(control => {
                    const nextControl = next.querySelector(`[form="${other.id}"]`);
                    if (nextControl) nextControl.replaceWith(control);
                });
            });
            current.replaceWith(next);
        });
        // Souhrn a historie odrazeji ulozenou skutecnost, nikoli hodnoty z jinych rozepsanych bloku.
        const overview = card.querySelector('.hr_employee_overview');
        const nextOverview = nextCard.querySelector('.hr_employee_overview');
        if (overview && nextOverview) overview.replaceWith(nextOverview);
        const history = card.querySelector('[data-hr-employee-history]')?.closest('section');
        const nextHistory = nextCard.querySelector('[data-hr-employee-history]')?.closest('section');
        if (history && nextHistory) history.replaceWith(nextHistory);
        // Portrét se ukládá také z Přehledu, jeho časová osa musí hned ukázat novou událost.
        if (key === 'photo') {
            const timeline = card.querySelector('.hr_employee_timeline_panel');
            const nextTimeline = nextCard.querySelector('.hr_employee_timeline_panel');
            if (timeline && nextTimeline) timeline.replaceWith(nextTimeline);
        }
        initHr(card);
        // Jiz navazane checkboxy pouziji aktualni dostupnost MAIN a nezdvoji handlery.
        card.querySelectorAll('[data-hr-branch-list]').forEach(list => list.dispatchEvent(new Event('change', { bubbles: true })));
        initEmployeeForms(card);
    };

    // Jednotlive prenosy nemaji limit souctu velikosti. Uspesne tokeny si pri chybe pamatujeme pro dalsi pokus.
    const prepareEmployeeDocuments = async (form, body, card, key) => {
        const input=form.querySelector('[data-hr-document-files]');
        if (!input) return;
        const files=[...input.files],purpose=String(body.get('cb_action')),person=String(body.get('id_person')),type=String(body.get('id_dokument_typ') || '0');
        body.delete(input.name);
        if (!files.length) return;
        let pending=employeeDocumentTransfers.get(form);
        if (!pending || pending.purpose!==purpose || pending.person!==person || pending.type!==type || pending.files.length!==files.length || files.some((file,i)=>pending.files[i]!==file)) {
            pending={purpose,person,type,files,tokens:files.map(()=>null),keys:files.map(()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join(''))};
            employeeDocumentTransfers.set(form,pending);
        }
        for (let i=0;i<files.length;i++) {
            if (pending.tokens[i]) continue;
            const progress = files.length > 1 ? ` ${i+1} z ${files.length}` : '';
            employeeNotice(card,key,`Nahrávám dokument${progress}: ${files[i].name}`,true);
            const upload=new FormData();
            for (const [name,value] of body) if (!(value instanceof File)) upload.append(name,value);
            upload.set('cb_action','hr_zamestnanec_dokument_pripravit');upload.set('document_purpose',purpose);upload.set('upload_key',pending.keys[i]);
            upload.append(input.name,files[i],files[i].name);
            const response=await fetch(form.action,{method:'POST',credentials:'same-origin',headers:{'X-Comeback-Form':'1','Accept':'application/json'},body:upload});
            const result=await response.json();
            if (!response.ok || result.success!==true || !/^[a-f0-9]{64}$/.test(result.token || '')) throw new Error(window.CB_CHYBY.responseMessage(response,result,'Přenos dokumentu selhal. Zkuste uložení znovu; již přenesené dokumenty se neopakují.'));
            pending.tokens[i]=result.token;
        }
        for (const token of pending.tokens) body.append('dokument_tokeny[]',token);
        employeeNotice(card,key,purpose==='hr_zamestnanec_dokumenty_pridat'?'Ukládám dokument…':'Ukládám dokumenty a změny…',true);
    };

    // Karta zachyti bublajici submit az po puvodnich validacich formulare, ale pred shell handlerem.
    const submitEmployeeForm = async event => {
        const form = event.target;
        const card = employeeCard();
        if (!(form instanceof HTMLFormElement) || !card?.contains(form) || !employeeForms.has(form)) return;
        if (event.defaultPrevented) { event.stopPropagation(); return; }
        event.preventDefault();
        event.stopPropagation();
        if (employeeSaving || !employeeChanged(form) || !form.reportValidity()) return;
        // Ukončení přepne aktuální smlouvu i přiřazení; jejich rozpracované hodnoty nesmíme přenést na jiný vztah.
        if (form.dataset.hrEmployeeForm === 'termination' && editableForms(card).some(other => other !== form
            && ['relation','relation-add','interruption','slot','function','branches'].includes(other.dataset.hrEmployeeForm) && employeeChanged(other))) {
            employeeNotice(card, 'termination', 'Nejprve uložte rozepsané změny pracovních vztahů, přerušení a přiřazení. Potom ukončete vybraný vztah.', false);
            return;
        }
        // Pridani dalsiho vztahu nesmi presmerovat rozepsane ukonceni nebo upravu na novou smlouvu.
        if (form.dataset.hrEmployeeForm==='relation-add' && editableForms(card).some(other=>other!==form
            && ['relation','interruption','termination'].includes(other.dataset.hrEmployeeForm) && employeeChanged(other))) {
            employeeNotice(card,'relation-add','Nejprve uložte rozepsanou úpravu, přerušení nebo ukončení stávajícího vztahu.',false);
            return;
        }
        const body = new FormData(form);
        const controls = [...form.elements].filter(control => 'disabled' in control);
        const disabled = controls.map(control => control.disabled);
        const scrollTop = card.scrollTop;
        const key = form.dataset.hrEmployeeForm;
        const panelId = form.closest('.hr_doc_panels > .hr_panel')?.id;
        let notice = null;
        let stored = false;
        employeeSaving = true;
        controls.forEach(control => { control.disabled = true; });
        form.setAttribute('aria-busy', 'true');
        try {
            await prepareEmployeeDocuments(form,body,card,key);
            const response = await fetch(form.action, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'X-Comeback-Form': '1', 'Accept': 'application/json' }, body
            });
            const result = await response.json();
            if (!response.ok || typeof result.redirect !== 'string') {
                throw new Error(window.CB_CHYBY.responseMessage(response, result, 'Formulář se nepodařilo odeslat.'));
            }
            stored = result.success === true;
            if (stored) employeeDocumentTransfers.delete(form);
            // Odmitnuty zapis neobnovujeme: jeho konkretni duvod nesmi prekryt chyba dalsiho pozadavku.
            if (!stored) {
                notice = employeeNotice(card, key, result.message, false, panelId);
                return;
            }
            employeeForms.set(form, employeeValues(form));
            const url = new URL(result.redirect, window.location.href);
            const id = form.elements.namedItem('id_person').value;
            if (url.origin !== location.origin || url.searchParams.get('m') !== 'hr' || url.searchParams.get('page') !== 'zamestnanec' || url.searchParams.get('id') !== id) {
                throw new Error('Server nevrátil očekávanou kartu zaměstnance.');
            }
            // Samostatná změna portrétu zachová původní režim karty i její otevřenou záložku.
            if (!['photo','documents'].includes(key)) url.searchParams.set('upravit', '1');
            // Partial oznaceni zajisti, ze spolecny index respektuje m=hr misto vychoziho Provozu.
            const refresh = await fetch(url, { credentials: 'same-origin', headers: { 'X-Comeback-PP-Only': '1', 'X-Comeback-Partial': '1' } });
            const html = await window.CB_CHYBY.readHtml(refresh, 'Obnovení karty zaměstnance selhalo.');
            const nextCard = new DOMParser().parseFromString(html, 'text/html').querySelector('.pp[data-page="zamestnanec"]');
            if (!nextCard) throw new Error('Obnovená stránka nemá platnou kartu zaměstnance.');
            refreshEmployeeBlock(card, nextCard, form);
            notice = employeeNotice(card, key, result.message, true, panelId);
        } catch (error) {
            // Po uspesnem POST a vypadku obnovy nesmime nabidnout nevedome opakovani uz provedeneho zapisu.
            notice = employeeNotice(card, key, (stored ? 'Změny byly uloženy, ale obnovení karty selhalo. ' : '') +
                window.CB_CHYBY.errorMessage(error, 'Uložení změn selhalo.'), false, panelId);
        } finally {
            controls.forEach((control, index) => { control.disabled = disabled[index]; });
            form.removeAttribute('aria-busy');
            employeeSaving = false;
            if (form.isConnected) syncEmployeeSave(form);
            card.scrollTop = scrollTop;
            notice?.scrollIntoView({ block: 'nearest' });
        }
    };

    // Nepoužitelný výběr odstraníme hned. Skutečný formát souboru ještě ověří server při přenosu.
    const employeeDocumentSelection = (field, files) => {
        const form = field.form;
        const file = files[0];
        const filename = file?.name.trim() ?? '';
        const suffix = filename.match(/\.(pdf|jpe?g|png)$/i)?.[0] ?? '';
        const limit = Number(field.dataset.maxFile);
        let error = '';
        if (files.length > 1) error = 'Vyberte jeden soubor.';
        else if (file && !suffix) error = 'Nepodporovaný formát souboru. Vyberte PDF, JPG nebo PNG.';
        else if (file?.size === 0) error = 'Soubor je prázdný. Vyberte jiný soubor.';
        else if (file && file.size > limit) {
            const maxMB = new Intl.NumberFormat('cs-CZ', { maximumFractionDigits:2 }).format(limit / 1048576);
            error = `Soubor překračuje povolenou velikost ${maxMB} MB. Vyberte menší soubor.`;
        }
        if (error) field.value = '';
        field.setCustomValidity(error);
        field.setAttribute('aria-invalid', String(Boolean(error)));
        form.querySelector('#hr-doc-file-error').textContent = error;

        // Plné původní jméno patří k výběru, upravit lze zvlášť pouze základ názvu dokumentu.
        const accepted = Boolean(file && !error);
        const choose = form.querySelector('[data-hr-document-choose]');
        const original = form.querySelector('[data-hr-document-original]');
        const save = form.querySelector('[data-hr-document-save]');
        const focusName = accepted && document.activeElement === choose;
        choose.hidden = accepted;
        original.textContent = accepted ? file.name : '';
        original.hidden = !accepted;
        form.querySelector('[data-hr-document-clear]').hidden = !accepted;
        save.hidden = !accepted;
        save.parentElement.hidden = !accepted;
        const label = form.querySelector('[data-hr-document-name]');
        const name = label.querySelector('input');
        name.maxLength = 200 - suffix.length;
        name.value = accepted ? (filename.slice(0, -suffix.length).trim() || 'Dokument').slice(0,name.maxLength) : '';
        name.disabled = !accepted;
        label.parentElement.hidden = !accepted;
        label.querySelector('[data-hr-document-suffix]').textContent = accepted ? suffix.toLowerCase() : '';
        if (focusName) name.focus();
    };

    // Tlačítko otevře nativní dialog. Zrušení výběru zachová ostatní údaje formuláře.
    document.addEventListener('click', event => {
        const button = event.target.closest?.('[data-hr-document-choose], [data-hr-document-clear]');
        if (!button) return;
        const field = button.form.querySelector('[data-hr-document-picker]');
        if (button.hasAttribute('data-hr-document-choose')) {
            field.click();
            return;
        }
        field.value = '';
        field.dispatchEvent(new Event('change', { bubbles:true }));
        button.form.querySelector('[data-hr-document-choose]').focus();
    });

    // Návrat na původní hodnotu opět ztlumí uložení, platnost se kontroluje i před odesláním.
    ['input', 'change'].forEach(type => document.addEventListener(type, event => {
        const field=event.target;
        const form = field.form;
        if (type === 'change' && form?.matches('[data-hr-document-filter]')) {
            form.requestSubmit();
            // Do načtení výsledku zobrazuje původní hodnoty. Zůstanou správné i po zrušení odchodu.
            form.reset();
            return;
        }
        if (field.matches?.('[data-hr-document-files]')) {
            const files=[...field.files];
            if (field.hasAttribute('data-hr-document-picker')) {
                if (type === 'change') employeeDocumentSelection(field, files);
            } else {
                const error = files.length > Number(field.dataset.maxCount) ? 'Vyberte méně dokumentů.' :
                    files.some(file=>file.size>Number(field.dataset.maxFile)) ? 'Soubor překračuje limit velikosti.' : '';
                field.setCustomValidity(error);
            }
        }
        if (form && employeeForms.has(form)) {
            if (field.matches?.('[data-hr-license-b]')) syncEmployeeLicense(form);
            syncEmployeeSave(form);
        }
    }));

    let leaveDialog = null;
    let approvedEmployeeNavigation = false;
    let approvedEmployeeUnload = false;
    const hasEmployeeChanges = () => editableForms(employeeCard()).some(employeeChanged);

    // Vlastni neblokujici dialog ma jednoznacne volby; opakovane kliknuti neotevre dalsi potvrzeni.
    const confirmEmployeeLeave = (onLeave) => {
        if (leaveDialog || employeeSaving) return;
        const card = employeeCard();
        const dialog = document.createElement('dialog');
        dialog.className = 'hr_employee_leave_dialog';
        dialog.setAttribute('aria-labelledby', 'hr-employee-leave-title');
        dialog.innerHTML = '<h2 id="hr-employee-leave-title">Neuložené změny</h2>' +
            '<p>Máte neuložené změny. Opravdu chcete odejít a zahodit je?</p>' +
            '<form method="dialog"><button class="hr_secondary_button" value="stay" autofocus>Zůstat a pokračovat v úpravách</button>' +
            '<button class="hr_danger_button hr_secondary_button" value="leave">Odejít a zahodit změny</button></form>';
        dialog.addEventListener('close', () => {
            const leave = dialog.returnValue === 'leave';
            dialog.remove();
            leaveDialog = null;
            if (leave && employeeCard() === card) onLeave();
        }, { once: true });
        leaveDialog = dialog;
        card.append(dialog);
        dialog.showModal();
    };

    // Zrusenou navigaci shell zopakuje az po vyslovne volbe zahodit zmeny.
    document.addEventListener('cb:main-before-load', event => {
        if (approvedEmployeeNavigation) { approvedEmployeeNavigation = false; return; }
        if (!employeeSaving && !hasEmployeeChanges()) return;
        event.preventDefault();
        confirmEmployeeLeave(() => {
            approvedEmployeeNavigation = true;
            window.CB_LOAD_MODULE(event.detail.module, true, new URLSearchParams(event.detail.params));
            // Odmitnuti navigace jeste pred udalosti nesmi schvalit nejaky pozdejsi odchod.
            approvedEmployeeNavigation = false;
        });
    });
    document.addEventListener('click', event => {
        const link = event.target.closest?.('a[href]');
        if (!employeeCard() || !link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target === '_blank' || link.hasAttribute('download')) return;
        const url = new URL(link.href, location.href);
        // Interni navigaci resi zrusitelna udalost shellu; kotva pouze posune stejnou stranku.
        if (url.origin === location.origin && url.searchParams.has('m')) return;
        if (url.href.split('#')[0] === location.href.split('#')[0] && url.hash) return;
        if (!employeeSaving && !hasEmployeeChanges()) return;
        event.preventDefault();
        event.stopPropagation();
        confirmEmployeeLeave(() => {
            approvedEmployeeUnload = true;
            window.location.assign(url.href);
        });
    }, true);
    window.addEventListener('beforeunload', event => {
        if (approvedEmployeeUnload) { approvedEmployeeUnload = false; return; }
        if (employeeSaving || hasEmployeeChanges()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    // Spolecny vstup inicializuje i nove vymenene bloky bez dalsich globalnich posluchacu.
    window.CB_HR_INIT = (scope) => { initHr(scope); initEmployeeForms(scope); };
    window.CB_HR_INIT(document);

})();
