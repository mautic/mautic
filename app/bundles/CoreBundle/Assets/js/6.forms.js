// Show overflow in the App Wrapper when a Chosen dropdown is shown
mQuery(document).on({
    // The order in which the handlers are registered matters
    "chosen:hiding_dropdown": function() {
        mQuery('#app-wrapper').css('overflow', 'hidden');
    },
    "chosen:showing_dropdown": function() {
        mQuery('#app-wrapper').css('overflow', 'visible');
    }
});

/**
 * Replace id and name of form elements within given container
 *
 * @param container
 * @param oldIdPrefix
 * @param oldNamePrefix
 * @param newIdPrefix
 * @param newNamePrefix
 */
Mautic.renameFormElements = function(container, oldIdPrefix, oldNamePrefix, newIdPrefix, newNamePrefix) {
    mQuery('*[id^="'+oldIdPrefix+'"]', container).each( function() {
        var id = mQuery(this).attr('id');
        id = id.replace(oldIdPrefix, newIdPrefix);
        mQuery(this).attr('id', id);

        var name = mQuery(this).attr('name');
        if (name) {
            name = name.replace(oldNamePrefix, newNamePrefix);
            mQuery(this).attr('name', name);
        }
    });

    mQuery('label[for^="'+oldIdPrefix+'"]', container).each( function() {
        var id = mQuery(this).attr('for');
        id = id.replace(oldIdPrefix, newIdPrefix);
        mQuery(this).attr('for', id);
    });
};

Mautic.formChangeTrackers = {};

Mautic.getFormSnapshot = (() => {
    const fileIds = new WeakMap();
    let nextFileId = 0;

    return (form) => {
        const entries = [];
        const files = [];
        const formData = new FormData(form);
        form.querySelectorAll('.button-clicked').forEach((hidden) => {
            formData.delete(hidden.name);
        });

        formData.forEach((value, name) => {
            if (name === '_token' || /\[_token\]$/.test(name)) {
                return;
            }

            const fileEntry = value instanceof File && value.size > 0
                ? {name: value.name, size: value.size, lastModified: value.lastModified}
                : value instanceof File ? {name: value.name, size: value.size} : value;
            entries.push([name, fileEntry]);
        });

        Array.from(form.elements).forEach((input) => {
            if (!input.matches('input[type="file"]:enabled[name]')) {
                return;
            }
            Array.from(input.files).forEach((file) => {
                if (!fileIds.has(file)) {
                    fileIds.set(file, ++nextFileId);
                }
                files.push([input.name, fileIds.get(file)]);
            });
        });

        if (typeof ckEditors !== 'undefined') {
            ckEditors.forEach((editor, textarea) => {
                if (form.contains(textarea) && typeof editor.getData === 'function') {
                    entries.push([textarea.name, editor.getData()]);
                }
            });
        }

        return JSON.stringify({entries, files});
    };
})();

Mautic.initializeFormChangeTracking = (formName) => {
    if (Mautic.formChangeTrackers[formName]) {
        Mautic.formChangeTrackers[formName].abort();
        delete Mautic.formChangeTrackers[formName];
    }

    const form = document.querySelector(`form[name="${CSS.escape(formName)}"]`);
    const cancelButtons = form ? form.querySelectorAll('button.btn-cancel[id]') : [];
    if (!cancelButtons.length) {
        return;
    }

    const controller = new AbortController();
    const {signal} = controller;
    Mautic.formChangeTrackers[formName] = controller;

    const cancelIds = Array.from(cancelButtons, (button) => button.id);
    const cancelLabels = {};
    cancelButtons.forEach((button) => {
        cancelLabels[button.id] = button.textContent.trim();
    });

    let baseline = Mautic.getFormSnapshot(form);
    let interacted = false;
    let userEdited = false;
    let dirty = false;
    let discardConfirmed = false;
    let discarded = false;

    const findButtons = (id) => mQuery(document.getElementById(id))
        .add(document.getElementById(`${id}_modal`))
        .add(`[id^="${CSS.escape(id)}_toolbar"]`);

    const renderLabels = () => {
        cancelIds.forEach((id) => {
            const label = dirty ? cancelLabels[id] : mauticLang['mautic.core.form.close'];
            findButtons(id).each((index, button) => {
                const textNode = Array.from(button.childNodes).reverse().find((node) =>
                    node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '');
                if (textNode) {
                    textNode.textContent = ` ${label}`;
                }
            });
        });
    };

    const refresh = () => {
        if (!form.isConnected) {
            controller.abort();
            return false;
        }

        const changed = Mautic.getFormSnapshot(form) !== baseline;
        if (changed !== dirty) {
            dirty = changed;
            renderLabels();
        }
        return dirty;
    };

    const settleBaseline = () => {
        if (!userEdited && form.isConnected) {
            baseline = Mautic.getFormSnapshot(form);
            dirty = false;
            renderLabels();
        }
    };

    renderLabels();
    const loadedEvent = `mautic:onPageLoad:after.formchange${formName}`;
    mQuery(document).one(loadedEvent, () => window.setTimeout(settleBaseline, 0));
    signal.addEventListener('abort', () => mQuery(document).off(loadedEvent));

    ['pointerdown', 'keydown'].forEach((type) => {
        document.addEventListener(type, () => {
            if (!form.isConnected) {
                controller.abort();
                return;
            }
            interacted = true;
            settleBaseline();
        }, {capture: true, signal});
    });

    mQuery(form).on('input.formchange change.formchange', () => {
        interacted = true;
        if (refresh()) {
            userEdited = true;
        }
    });
    signal.addEventListener('abort', () => mQuery(form).off('.formchange'));

    const observer = new MutationObserver(() => {
        if (interacted) {
            if (refresh()) {
                userEdited = true;
            }
        } else {
            settleBaseline();
        }
    });
    observer.observe(form, {childList: true, subtree: true});
    signal.addEventListener('abort', () => observer.disconnect());

    cancelButtons.forEach((button) => {
        mQuery(button).on('click.formchange', (event) => {
            if (discardConfirmed || !refresh()) {
                discardConfirmed = false;
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            if (mQuery('.confirmation-modal').length) {
                return;
            }

            discarded = false;
            const dialogTrigger = mQuery('<a>')
                .attr({
                    'data-confirm-text': mauticLang['mautic.core.form.discard'],
                    'data-cancel-text': mauticLang['mautic.core.form.cancel'],
                    'data-confirm-callback': 'confirmFormDiscard',
                })
                .data('discard', () => {
                    discarded = true;
                    discardConfirmed = true;
                    button.click();
                });

            Mautic.showConfirmation(dialogTrigger[0], mauticLang['mautic.core.form.discard_changes']);
            mQuery('.confirmation-modal').one('hidden.bs.modal', () => {
                if (discarded) {
                    return;
                }
                let controls = mQuery(form).find('.bottom-form-buttons button');
                cancelIds.forEach((id) => {
                    controls = controls.add(findButtons(id)
                        .closest('.modal-form-buttons, .toolbar-form-buttons').find('button'));
                });
                controls.prop('disabled', false);
                controls.find('.ri-spin').each((index, icon) => {
                    Object.keys(MauticVars.iconClasses || {}).forEach((id) => {
                        if (icon.classList.contains(id)) {
                            Mautic.stopIconSpinPostEvent(id);
                        }
                    });
                });
            });
        });
    });
    signal.addEventListener('abort', () => mQuery(cancelButtons).off('click.formchange'));
};

Mautic.confirmFormDiscard = (action, dialogTrigger) => {
    Mautic.dismissConfirmation();
    mQuery(dialogTrigger).data('discard')();
};

/**
 * Prepares form for ajax submission
 *
 * @param form
 */
Mautic.ajaxifyForm = function (formName) {
    Mautic.initializeFormFieldStateSwitcher(formName);
    Mautic.initializeFormChangeTracking(formName);

    // Prevent enter from submitting form and instead jump to next line
    var form = 'form[name="' + formName + '"]';

    // Handle Command+Enter (Mac) or Control+Enter (Windows/Linux) for form submission
    Mautic.addKeyboardShortcut(['meta+enter', 'ctrl+enter'], 'Submit form', function(e) {
        if (MauticVars.formSubmitInProgress) {
            return false;
        }

        // Find save button first then apply
        var saveButton = mQuery(form).find('button.btn-save');
        var applyButton = mQuery(form).find('button.btn-apply');

        var modalParent = mQuery(form).closest('.modal');
        var inMain = mQuery(modalParent).length > 0 ? false : true;

        if (mQuery(saveButton).length) {
            if (inMain) {
                if (mQuery(form).find('button.btn-save.btn-copy').length) {
                    mQuery(mQuery(form).find('button.btn-save.btn-copy')).trigger('click');
                    return;
                }
            } else {
                if (mQuery(modalParent).find('button.btn-save.btn-copy').length) {
                    mQuery(mQuery(modalParent).find('button.btn-save.btn-copy')).trigger('click');
                    return;
                }
            }
            mQuery(saveButton).trigger('click');
        } else if (mQuery(applyButton).length) {
            if (inMain) {
                if (mQuery(form).find('button.btn-apply.btn-copy').length) {
                    mQuery(mQuery(form).find('button.btn-apply.btn-copy')).trigger('click');
                    return;
                }
            } else {
                if (mQuery(modalParent).find('button.btn-apply.btn-copy').length) {
                    mQuery(mQuery(modalParent).find('button.btn-apply.btn-copy')).trigger('click');
                    return;
                }
            }
            mQuery(applyButton).trigger('click');
        }
    });

    // Handle Enter key for jumping to the next input
    mQuery(form + ' input, ' + form + ' select').off('keydown.ajaxform');
    mQuery(form + ' input, ' + form + ' select').on('keydown.ajaxform', function (e) {
        if (mQuery(e.target).hasClass('chosen-search-input')) {
            return;
        }

        if (e.keyCode == 13 && mQuery(e.target).is(':input')) {
            var inputs = mQuery(this).parents('form').eq(0).find(':input');
            if (inputs[inputs.index(this) + 1] != null) {
                inputs[inputs.index(this) + 1].focus();
            }
            e.preventDefault();
            return false;
        }
    });

    //activate the submit buttons so symfony knows which were clicked
    mQuery(form + ' :submit').each(function () {
        mQuery(this).off('click.ajaxform');
        mQuery(this).on('click.ajaxform', function () {
            if (mQuery(this).attr('name') && !mQuery('input[name="' + mQuery(this).attr('name') + '"]').length) {
                mQuery('input.button-clicked').remove(); // ensure the previously clicked buttons are gone
                mQuery('form[name="' + formName + '"]').append(
                    mQuery('<input type="hidden" class="button-clicked">').attr({
                        name: mQuery(this).attr('name'),
                        value: mQuery(this).attr('value')
                    })
                );
            }
        });
    });

    //activate the forms
    mQuery(form).off('submit.ajaxform');
    mQuery(form).on('submit.ajaxform', (function (e) {
        e.preventDefault();
        var form = mQuery(this);

        // Sync CKEditor content (including source mode) before AJAX submission
        if (typeof ckEditors !== 'undefined' && ckEditors.size > 0) {
            form.find('textarea.editor').each(function() {
                var editor = ckEditors.get(this);
                if (editor && typeof editor.updateSourceElement === 'function') {
                    editor.updateSourceElement();
                }
            });
        }

        if (MauticVars.formSubmitInProgress) {
            return false;
        } else {
            var callbackAsync = form.data('submit-callback-async');
            if (callbackAsync && typeof Mautic[callbackAsync] == 'function') {
                Mautic[callbackAsync].apply(this, [form, function() {
                    Mautic.postMauticForm(form);
                }]);
            } else {
                var callback = form.data('submit-callback');

                // Allow a callback to do stuff before submit and abort if needed
                if (callback && typeof Mautic[callback] == 'function') {
                    if (!Mautic[callback]()) {
                        return false;
                    }
                }

                Mautic.postMauticForm(form);
            }
        }

        return false;
    }));
};

/**
 * Post a form
 *
 * @param form
 */
Mautic.postMauticForm = function(form) {
    MauticVars.formSubmitInProgress = true;
    Mautic.postForm(form, function (response) {
        if (response.inMain) {
            Mautic.processPageContent(response);
        } else {
            Mautic.processModalContent(response, '#' + response.modalId);
        }
    });
};

/**
 * Reset form fields
 *
 * @param form
 */
Mautic.resetForm = function(form) {
    mQuery(':input', form)
        .not(':button, :submit, :reset, :hidden')
        .val('')
        .removeAttr('checked')
        .prop('checked', false)
        .removeAttr('selected')
        .prop('selected', false);

    mQuery(form).find('select:not(.not-chosen):not(.multiselect)').each(function() {
        mQuery(this).find('option:selected').prop('selected', false)
        mQuery(this).trigger('chosen:updated');
    });
};


/**
 * Posts a form and returns the output.
 * Uses jQuery form plugin so it handles files as well.
 *
 * @param form
 * @param callback
 */
Mautic.postForm = function (form, callback, extraData = {}) {
    form = mQuery(form);

    var modalParent = form.closest('.modal');
    var inMain = mQuery(modalParent).length === 0;

    var action = form.attr('action');

    if (!inMain) {
        var modalTarget = '#' + mQuery(modalParent).attr('id');
        Mautic.startModalLoadingBar(modalTarget);
    }
    var showLoading = (!inMain || form.attr('data-hide-loadingbar')) ? false : true;

    form.ajaxSubmit({
        data: extraData,
        showLoadingBar: showLoading,
        success: function (data) {
            form.trigger('submit:success', [action, data, inMain]);
            if (!inMain) {
                Mautic.stopModalLoadingBar(modalTarget);
            }

            if (data.redirect) {
                Mautic.redirectWithBackdrop(data.redirect);
            } else {
                MauticVars.formSubmitInProgress = false;
                if (!inMain) {
                    var modalId = mQuery(modalParent).attr('id');
                }

                if (data.sessionExpired) {
                    if (!inMain) {
                        mQuery('#' + modalId).each((index, element) => Mautic.hideModal(element));
                        mQuery('.modal-backdrop').remove();
                    }
                    Mautic.processPageContent(data);
                } else if (callback) {
                    data.inMain = inMain;

                    if (!inMain) {
                        data.modalId = modalId;
                    }

                    if (typeof callback == 'function') {
                        callback(data);
                    } else if (typeof Mautic[callback] == 'function') {
                        Mautic[callback](data);
                    }
                }
            }
        },
        error: function (request, textStatus, errorThrown) {
            MauticVars.formSubmitInProgress = false;

            Mautic.processAjaxError(request, textStatus, errorThrown, inMain);
        }
    });
};


/**
 * Initialize form field state switcher
 *
 * @param formName
 */
Mautic.initializeFormFieldStateSwitcher = function (formName)
{
    Mautic.switchFormFieldState(formName);

    mQuery('form[name="'+formName+'"]').on('change', function() {
        Mautic.switchFormFieldState(formName);
    });
};

/**
 * Switch form field state based on selected values
 *
 * Possible state: visible, disabled
 */
Mautic.switchFormFieldState = function (formName) {
    var form   = mQuery('form[name="'+formName+'"]');
    var visibleFields = {};
    var disabledFields = {};
    var fieldsPriority = {};

    var getFieldParts = function(fieldName) {
        var returnObject = {"name": fieldName, "attribute": ''};
        if (fieldName.search(':') !== -1) {
            var returnArray = fieldName.split(':');
            returnObject.name = returnArray[0];
            returnObject.attribute = returnArray[1];
        }

        return returnObject;
    };

    var checkValueCondition = function (sourceFieldVal, condition) {
        var state = true;
        if (typeof condition == 'object') {
            state = mQuery.inArray(sourceFieldVal, condition) !== -1;
        } else if (condition == 'empty' || (condition == 'notEmpty')) {
            var isEmpty = (sourceFieldVal == '' || sourceFieldVal == null || sourceFieldVal == 'undefined');
            state = (condition == 'empty') ? isEmpty : !isEmpty;
        } else if (condition !== sourceFieldVal) {
            state = false;
        }

        return state;
    };

    var checkFieldCondition = function (fieldId, attribute, condition) {
        var state = true;

        if (attribute) {
            // Compare the attribute value
            if (typeof mQuery('#' + fieldId).attr(attribute) !== 'undefined') {
                var field = '#' + fieldId;
            } else if (mQuery('#' + fieldId).is('select')) {
                // Check the value option
                var field = mQuery('#' + fieldId +' option[value="' + mQuery('#' + fieldId).val() + '"]');
            } else {
                return state;
            }

            var attributeValue = (typeof mQuery(field).attr(attribute) !== 'undefined') ? mQuery(field).attr(attribute) : null;

            return checkValueCondition(attributeValue, condition);
        } else if (mQuery('#' + fieldId).is(':checkbox') || mQuery('#' + fieldId).is(':radio')) {
            return (condition == 'checked' && mQuery('#' + fieldId).is(':checked')) || (condition == '' && !mQuery('#' + fieldId).is(':checked'));
        }

        return checkValueCondition(mQuery('#' + fieldId).val(), condition);
    }

    var processConditions = function (attribute, checkState, shouldInvert) {
        form.find('[' + attribute + ']').each(function(_, el) {
            var field = mQuery(el);
            var conditions = JSON.parse(field.attr(attribute));

            mQuery.each(conditions, function(fieldId, condition) {
                var fieldParts = getFieldParts(fieldId);
                var stateId = field.attr('id');

                // Evaluate the condition and apply inversion if needed
                var conditionResult = checkFieldCondition(fieldParts.name, fieldParts.attribute, condition);
                if (shouldInvert) {
                    conditionResult = !conditionResult;
                }

                // Set the state only if it's undefined or follows OR logic
                if (typeof checkState[stateId] === 'undefined' || !checkState[stateId]) {
                    checkState[stateId] = conditionResult;
                }
            });
        });
    };

    var toggleFieldOff = function (field) {
        // Set Yes/No toggle to No.
        if (field.attr('onchange')?.includes('Mautic.toggleYesNo(this)')
            && field.val() === "1"
            && field.is(':checked')
        ) {
            label = field.siblings('.toggle__label')
            if (label.attr('aria-checked') === "true") {
                label.trigger('click');
            }
        }
    }

    // find all fields to show
    processConditions('data-show-on', visibleFields, false);

    // find all fields to hide
    form.find('[data-hide-on]').each(function(index, el) {
        var field  = mQuery(el);
        var hideOn = JSON.parse(field.attr('data-hide-on'));

        if (typeof hideOn.display_priority !== 'undefined') {
            fieldsPriority[field.attr('id')] = 'hide';
            delete hideOn.display_priority;
        }

        mQuery.each(hideOn, function(fieldId, condition) {
            var fieldParts = getFieldParts(fieldId);

            // Treat multiple fields as OR statements
            if (typeof visibleFields[field.attr('id')] === 'undefined' || visibleFields[field.attr('id')]) {
                visibleFields[field.attr('id')] = !checkFieldCondition(fieldParts.name, fieldParts.attribute, condition);
            }
        });
    });

    // show/hide according to conditions
    mQuery.each(visibleFields, function(fieldId, show) {
        var field = mQuery('#' + fieldId);
        var fieldContainer = field.closest('[class*="col-"]');
        if (show) {
            fieldContainer.fadeIn();
        } else {
            toggleFieldOff(field);
            fieldContainer.fadeOut();
        }
    });

    // find all fields to enable
    processConditions('data-enable-on', disabledFields, true);
    // find all fields to disable
    processConditions('data-disable-on', disabledFields, false);

    // disable according to conditions
    mQuery.each(disabledFields, function(fieldId, disable) {
        var field = mQuery('#' + fieldId)
        if (disable) {
            toggleFieldOff(field);
            field.addClass('disabled', disable);
            field.attr('disabled', 'disabled');
        } else {
            field.removeClass('disabled', disable);
            field.removeAttr('disabled');
        }

    });
};

/**
 * Inserts a new row into a chosen select box
 *
 * @param response
 */
Mautic.updateEntitySelect = function (response) {
    var mQueryParent = (window.opener) ? window.opener.mQuery : mQuery;

    if (response.id) {
        // New entity added through a popup so update the chosen
        var newOption = mQuery('<option />').val(response.id);
        var el = '#' + response.updateSelect;
        var optionName = response.optionLabel || response.name;
        newOption.html(optionName);

        var sortOptions = function (options) {
            return options.sort(function (a, b) {
                var alc = a.text ? a.text.toLowerCase() : mQuery(a).attr("label").toLowerCase();
                var blc = b.text ? b.text.toLowerCase() : mQuery(b).attr("label").toLowerCase();
                return alc > blc ? 1 : alc < blc ? -1 : 0;
            });
        }

        var emptyOption = false,
            createNewOption = false;

        if (mQueryParent(el).prop('disabled')) {
            mQueryParent(el).prop('disabled', false);
            var emptyOption = mQuery('<option value="">' + mauticLang.chosenChooseOne + '</option>');
        } else {
            if (mQueryParent(el + ' option[value=""]').length) {
                emptyOption = mQueryParent(el + ' option[value=""]').clone();
                // Remove the empty option and add it back after sorting
                mQueryParent(el + ' option[value=""]').remove();
            }

            if (mQueryParent(el + ' option[value="new"]').length) {
                createNewOption = mQueryParent(el + ' option[value="new"]').clone();
                // Remove the new option and add it back after sorting
                mQueryParent(el + ' option[value="new"]').remove();
            }
        }

        if (response.group) {
            var optgroup = el + ' optgroup[label="'+response.group+'"]';
            if (mQueryParent(optgroup).length) {
                // update option when new option equal with option item in group.
                var firstOptionGroups = mQueryParent(optgroup);
                var isUpdateOption = false;
                firstOptionGroups.each(function () {
                    var firstOptions = mQuery(this).children();
                    for (var i = 0; i < firstOptions.length; i++) {
                        if (firstOptions[i].value === response.id.toString()) {
                            firstOptions[i].text = optionName;
                            isUpdateOption = true;
                            break;
                        }
                    }
                });

                if (!isUpdateOption) {
                    //the optgroup exist so append to it
                    mQueryParent(optgroup).append(newOption);
                }
            } else {
                //create the optgroup
                var newOptgroup = mQuery('<optgroup label= />');
                newOption.appendTo(newOptgroup);
                mQueryParent(newOptgroup).appendTo(mQueryParent(el));
            }

            var optionGroups = sortOptions(mQueryParent(el + ' optgroup'));

            optionGroups.each(function () {
                var options = sortOptions(mQuery(this).children());
                mQuery(this).html(options);
            });

            var appendOptions = optionGroups;
        } else {
            newOption.appendTo(mQueryParent(el));

            var appendOptions = sortOptions(mQueryParent(el).children());
        }

        mQueryParent(el).html(appendOptions);

        if (createNewOption) {
            mQueryParent(el).prepend(createNewOption);
        }

        if (emptyOption) {
            mQueryParent(el).prepend(emptyOption);
        }

        newOption.prop('selected', true);
        mQueryParent(el).val(response.id).trigger("chosen:updated").trigger("change");
    }

    if (window.opener) {
        window.close();
    } else {
        mQueryParent('#MauticSharedModal').each((index, element) => Mautic.hideModal(element));
    }
};

/**
 * Toggles the class for yes/no button groups
 * @param {HTMLElement} element - The toggle label element
 */
Mautic.toggleYesNo = function(element) {
    let $label = mQuery(element),
        $toggle = $label.closest('.toggle'),
        yesId = $label.data('yes-id'),
        noId = $label.data('no-id'),
        $yesInput = mQuery('#' + yesId),
        $noInput = mQuery('#' + noId),
        $switchEl = $toggle.find('.toggle__switch'),
        $toggleLabel = $toggle.find('.toggle__label'),
        $textEl = $toggle.find('.toggle__text'),
        isYes = $yesInput.is(':checked');

    if ($toggle.hasClass('toggle--disabled') || $toggle.hasClass('toggle--readonly')) {
        return;
    }

    $noInput.prop('checked', isYes);
    $yesInput.prop('checked', !isYes).trigger('change');
    $switchEl.toggleClass('toggle__switch--checked', !isYes);
    $textEl.text($toggle.data(isYes ? 'no' : 'yes'));
    $toggleLabel.attr('aria-checked', !isYes);

    Mautic.updatePublishingToggle(element);
};

Mautic.updatePublishingToggle = function(element) {
    let $label = mQuery(element),
        $toggle = $label.closest('.toggle'),
        $form = $toggle.closest('form'),
        yesId = $label.data('yes-id'),
        $yesInput = mQuery('#' + yesId),
        $textEl = $toggle.find('.toggle__text'),
        isYes = $yesInput.is(':checked'),
        yesText = $toggle.data('yes'),
        noText = $toggle.data('no'),
        noneText = $toggle.data('none'),
        startText = $toggle.data('start'),
        bothText = $toggle.data('both'),
        endText = $toggle.data('end'),
        $publishUp = $form.find('input[name$="[publishUp]"]'),
        $publishDown = $form.find('input[name$="[publishDown]"]'),
        hasPublishUp = $publishUp.length && $publishUp.val().trim() !== '',
        hasPublishDown = $publishDown.length && $publishDown.val().trim() !== '';

    // Toggle schedule options notice for Segment Emails based on isPublished state
    const $scheduleOptionsNotice = $form.find('#scheduleOptionsNotice');
    if ($scheduleOptionsNotice.length) {
        $scheduleOptionsNotice.toggle(isYes);
    }

    // Inner function to toggle publish fields and datepicker buttons
    function togglePublishFields(enable) {
        [$publishUp, $publishDown].forEach($input => {
            $input.prop('disabled', !enable);
            $input.closest('.form-group').find(`label.btn-datepicker[for="${$input.attr('id')}"]`)
                .toggleClass('disabled', !enable)
                .attr('aria-disabled', !enable);
        });
    }

    if (typeof noneText !== 'undefined') {
        if (isYes) {
            $textEl.text(hasPublishUp && hasPublishDown ? bothText : hasPublishUp ? startText : hasPublishDown ? endText : yesText);
            togglePublishFields(true);
        } else {
            $textEl.text(hasPublishUp || hasPublishDown ? noneText : noText);
            togglePublishFields(false);
        }
    } else {
        $textEl.text(isYes ? yesText : noText);
    }
};

// Initialize publishing toggles on page load and re-initialize after AJAX content is loaded
Mautic.initializePublishingToggles = function() {
    mQuery('.toggle[data-none]').each(function() {
        const $label = mQuery(this).find('.toggle__label');
        Mautic.updatePublishingToggle($label);
    });

    mQuery('input[name$="[publishUp]"], input[name$="[publishDown]"]').off('change').on('change', function() {
        const $form = mQuery(this).closest('form');
        $form.find('.toggle[data-none]').each(function() {
            const $label = mQuery(this).find('.toggle__label');
            Mautic.updatePublishingToggle($label);
        });
    });
};

mQuery(document).ready(Mautic.initializePublishingToggles);
mQuery(document).ajaxComplete(Mautic.initializePublishingToggles);

/**
 * Handles keydown events for accessibility
 * @param {KeyboardEvent} event - The keydown event
 * @param {HTMLElement} element - The toggle label element
 */
Mautic.handleKeyDown = function(event, element) {
    if (event.key === ' ' || event.key === 'Enter') {
        event.preventDefault();
        Mautic.toggleYesNo(element);
    }
};

Mautic.initTactileToggles = function() {
    let drag = null,
        suppressClick = false;

    const finish = (event) => {
        if (!drag || event.pointerId !== drag.pointerId) {
            return;
        }

        const {switchEl, label, wasChecked, x, max} = drag,
            moved = drag.moved && event.type !== 'pointercancel',
            nowChecked = moved ? x > max / 2 : wasChecked;

        drag = null;
        switchEl.classList.remove('toggle__switch--pressed', 'toggle__switch--dragging');
        switchEl.style.removeProperty('--knob-x');
        switchEl.classList.toggle('toggle__switch--checked', wasChecked);

        if (moved) {
            suppressClick = true;
            setTimeout(() => { suppressClick = false; }, 0);
            if (nowChecked !== wasChecked) {
                Mautic.toggleYesNo(label);
            }
        }
    };

    document.addEventListener('pointerdown', (event) => {
        const switchEl = event.target.closest?.('.toggle__switch');
        const $toggle = switchEl && mQuery(switchEl).closest('.toggle');

        if (!switchEl || drag || event.button !== 0 || $toggle.hasClass('toggle--disabled') || $toggle.hasClass('toggle--readonly')) {
            return;
        }

        const style = getComputedStyle(switchEl),
            travel = parseFloat(style.getPropertyValue('--travel')),
            wasChecked = switchEl.classList.contains('toggle__switch--checked');

        switchEl.classList.add('toggle__switch--pressed');
        const squish = parseFloat(getComputedStyle(switchEl).getPropertyValue('--squish'));
        const max = travel - squish;

        drag = {
            pointerId: event.pointerId,
            switchEl,
            label: $toggle.find('.toggle__label')[0],
            startX: event.clientX,
            dir: style.direction === 'rtl' ? -1 : 1,
            wasChecked,
            max,
            x: wasChecked ? max : 0,
            origin: wasChecked ? max : 0,
            moved: false
        };
        switchEl.setPointerCapture?.(event.pointerId);
    });

    document.addEventListener('pointermove', (event) => {
        if (!drag || event.pointerId !== drag.pointerId) {
            return;
        }

        const dx = (event.clientX - drag.startX) * drag.dir;

        if (!drag.moved && Math.abs(dx) < 3) {
            return;
        }

        drag.moved = true;
        drag.x = Math.min(drag.max, Math.max(0, drag.origin + dx));
        drag.switchEl.classList.add('toggle__switch--dragging');
        drag.switchEl.style.setProperty('--knob-x', drag.x + 'px');
        drag.switchEl.classList.toggle('toggle__switch--checked', drag.x > drag.max / 2);
    });

    document.addEventListener('pointerup', finish);
    document.addEventListener('pointercancel', finish);

    document.addEventListener('click', (event) => {
        if (suppressClick && event.target.closest?.('.toggle__label')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            suppressClick = false;
        }
    }, true);
};

Mautic.initTactileToggles();

/**
 * Removes a list option from a list generated by ListType
 * @param el
 */
Mautic.removeFormListOption = function (el) {
    var sortableDiv = mQuery(el).parents('div.sortable');
    mQuery(sortableDiv).remove();
};

/**
 * Creates a select option element with a name and label
 * @param value
 * @param label
 */
Mautic.createOption = function (value, label) {
    return mQuery('<option/>')
        .attr('value', value)
        .text(label);
}

/**
 * Updates operator select and value input format based on selected field and operator
 *
 * @param field
 * @param action
 * @param valueOnChange
 */
Mautic.updateFieldOperatorValue = function(field, action, valueOnChange, valueOnChangeArguments) {
    var fieldId = mQuery(field).attr('id');
    Mautic.activateLabelLoadingIndicator(fieldId);

    if (fieldId.indexOf('_operator') !== -1) {
        var fieldType = 'operator';
    } else if (fieldId.indexOf('_field') !== -1) {
        var fieldType = 'field';
    } else {
        return;
    }

    var fieldPrefix = fieldId.slice(0,-1 * fieldType.length);
    var fieldAlias = mQuery('#'+fieldPrefix+'field').val();
    var fieldOperator = mQuery('#'+fieldPrefix+'operator').val();

    Mautic.ajaxActionRequest(action, {'alias': fieldAlias, 'operator': fieldOperator, 'changed': fieldType}, function(response) {
        if (typeof response.options != 'undefined') {
            var valueField = mQuery('#'+fieldPrefix+'value');
            var valueFieldAttrs = {
                'class': valueField.attr('class'),
                'id': valueField.attr('id'),
                'name': valueField.attr('name').replace(/\[\]$/, ''),
                'autocomplete': valueField.attr('autocomplete'),
                'value': valueField.val()
            };

            if (mQuery('#'+fieldPrefix+'value_chosen').length) {
                valueFieldAttrs['value'] = '';
                Mautic.destroyChosen(valueField);
            }

            if (!mQuery.isEmptyObject(response.options) && response.fieldType !== 'number') {
                var newValueField = mQuery('<select/>')
                    .attr('class', valueFieldAttrs['class'])
                    .attr('id', valueFieldAttrs['id'])
                    .attr('name', valueFieldAttrs['name'])
                    .attr('autocomplete', valueFieldAttrs['autocomplete'])
                    .attr('value', valueFieldAttrs['value'])
                    .removeAttr('multiple');

                var multiple = (fieldOperator === 'in' || fieldOperator === '!in');
                if (multiple) {
                    newValueField.attr('multiple', 'multiple');

                    // Update the name
                    var newName =  newValueField.attr('name') + '[]';
                    newValueField.attr('name', newName);
                    newValueField.attr('data-placeholder', mauticLang['chosenChooseMore']);
                }

                mQuery.each(response.options, function(value, optgroup) {
                    if (typeof optgroup === 'object') {
                        var optgroupEl = mQuery('<optgroup/>').attr('label', value);
                        mQuery.each(optgroup, function(optVal, label) {
                            var option = Mautic.createOption(optVal, label);

                            if (response.optionsAttr && response.optionsAttr[optVal]) {
                                mQuery.each(response.optionsAttr[optVal], function(optAttr, optVal) {
                                    option.attr(optAttr, optVal);
                                });
                            }

                            optgroupEl.append(option)
                        });
                        newValueField.append(optgroupEl);
                    } else {
                        var option = Mautic.createOption(value, optgroup);

                        if (response.optionsAttr && response.optionsAttr[value]) {
                            mQuery.each(response.optionsAttr[value], function(optAttr, optVal) {
                                option.attr(optAttr, optVal);
                            });
                        }

                        newValueField.append(option);
                    }
                });
                newValueField.val(valueFieldAttrs['value']);
                valueField.replaceWith(newValueField);

                Mautic.activateChosenSelect(newValueField);
            } else {
                var newValueField = mQuery('<input/>')
                    .attr('type', 'text')
                    .attr('class', valueFieldAttrs['class'])
                    .attr('id', valueFieldAttrs['id'])
                    .attr('name', valueFieldAttrs['name'])
                    .attr('autocomplete', valueFieldAttrs['autocomplete'])
                    .attr('value', valueFieldAttrs['value']);

                if (response.disabled) {
                    newValueField.attr('value', '');
                    newValueField.prop('disabled', true);
                }

                valueField.replaceWith(newValueField);

                if (response.fieldType == 'date' || response.fieldType == 'datetime') {
                    Mautic.activateDateTimeInputs(newValueField, response.fieldType);
                }
            }

            if (valueOnChange && typeof valueOnChange == 'function') {
                mQuery('#'+fieldPrefix+'value').on('change', function () {
                    if (typeof valueOnChangeArguments != 'object') {
                        valueOnChangeArguments = [];
                    }
                    valueOnChangeArguments.unshift(mQuery('#'+fieldPrefix+'value'));

                    valueOnChange.apply(null, valueOnChangeArguments);
                });
            }

            if (!mQuery.isEmptyObject(response.operators)) {
                var operatorField = mQuery('#'+fieldPrefix+'operator');

                Mautic.destroyChosen(operatorField);

                var operatorFieldAttrs = {
                    'class': operatorField.attr('class'),
                    'id': operatorField.attr('id'),
                    'name': operatorField.attr('name'),
                    'autocomplete': operatorField.attr('autocomplete'),
                    'value': operatorField.val()
                };

                var newOperatorField = mQuery('<select/>')
                    .attr('class', operatorFieldAttrs['class'])
                    .attr('id', operatorFieldAttrs['id'])
                    .attr('name', operatorFieldAttrs['name'])
                    .attr('autocomplete', operatorFieldAttrs['autocomplete'])
                    .attr('value', operatorFieldAttrs['value'])
                    .attr('onchange', 'Mautic.updateLeadFieldValues(this)');
                mQuery.each(response.operators, function(optionVal, optionKey) {
                    newOperatorField.append(Mautic.createOption(optionKey, optionVal));
                });
                newOperatorField.val(operatorField.val());
                operatorField.replaceWith(newOperatorField);
                Mautic.activateChosenSelect(newOperatorField);
            }
        }
        Mautic.removeLabelLoadingIndicator();
    }, false, false, "POST");
};
