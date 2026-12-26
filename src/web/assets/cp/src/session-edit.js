// ==========================================================================

// Events Plugin for Craft CMS
// Author: Verbb - https://verbb.io/

// ==========================================================================

(function($) {

if (typeof Craft.Events === 'undefined') {
    Craft.Events = {};
}

// Craft renders these with different input types on desktop and mobile. The hidden inputs are their locale and time zone.
const dateInputSelector = '.datewrapper input:not([type="hidden"])';
const timeInputSelector = '.timewrapper input:not([type="hidden"])';

Craft.Events.SessionEdit = Garnish.Base.extend({
    init: function(id) {
        // Target the entire slide-out pane (we can't edit sessions in the traditional sense outside)
        this.$pane = $('#' + id);
        this.$container = this.$pane.parents('form');

        this.$startDate = this.$container.find('[data-attribute="start-date"]');
        this.$startDateInput = this.$startDate.find(dateInputSelector);
        this.$startTimeInput = this.$startDate.find(timeInputSelector);
        this.$startDateOffsetInput = this.$container.find('[id$="occurrence-range-start-date-offset"]');

        this.$endDate = this.$container.find('[data-attribute="end-date"]');
        this.$endDateInput = this.$endDate.find(dateInputSelector);
        this.$endTimeInput = this.$endDate.find(timeInputSelector);
        this.$endDateOffsetInput = this.$container.find('[id$="occurrence-range-end-date-offset"]');

        this.$frequency = this.$container.find('[data-attribute="frequency-data-type"] select');
        this.frequency = this.$frequency.length ? this.$frequency.val() : null;

        this.$occurrenceType = this.$container.find('.occurrence-range-field input');
        this.$occurrenceTypeStartDate = this.$container.find('[data-attribute="occurrence-range-start-date"]');
        this.$occurrenceTypeStartDateInput = this.$occurrenceTypeStartDate.find(dateInputSelector);
        this.$occurrenceTypeEndDate = this.$container.find('[data-attribute="occurrence-range-end-date"]');
        this.$occurrenceTypeEndDateInput = this.$occurrenceTypeEndDate.find(dateInputSelector);

        // Session capacity: same pattern as event capacity (auto = readOnly so empty value still posts)
        this.$sessionCapacityField = this.$container.find('[data-attribute="session-capacity"]');
        if (this.$sessionCapacityField.length) {
            this.$sessionCapacityInput = this.$sessionCapacityField.find('input');
            this.savedSessionCapacity = this.$sessionCapacityInput.val();

            this.$sessionCapacityEditBtn = $('<button/>', {
                type: 'button',
                class: 'icon',
                'data-icon': this.savedSessionCapacity ? 'remove' : 'edit',
                style: 'position: absolute; top: 50%; right: -2px; transform: translateY(-50%); width: 24px; color: #586673;',
            });

            if (!this.$sessionCapacityField.find('.input button').length) {
                this.$sessionCapacityField.find('.input').append(this.$sessionCapacityEditBtn);
            }

            this.addListener(this.$sessionCapacityEditBtn, 'click', 'toggleSessionCapacityEdit');
        }

        // Store the current dates in case we modify them to determine a diff
        this.currentStartDate = this.getSavedDate(this.$startDate, 'data-saved-start-date');
        this.currentEndDate = this.getSavedDate(this.$endDate, 'data-saved-end-date');

        // Week "Repeat On" values must include the current day
        this.addListener(this.$startDateInput, 'change', 'updateWeekRepeatOptions');

        // Month "Repeat On" dates are dynamic
        this.addListener(this.$startDateInput, 'change', 'updateMonthRepeatOptions');

        // When editing an occurence, we should update the tooltip with the proposed changes
        this.addListener(this.$startDateInput, 'change', 'updateOccurenceHint');
        this.addListener(this.$startTimeInput, 'change', 'updateOccurenceHint');
        this.addListener(this.$endDateInput, 'change', 'updateOccurenceHint');
        this.addListener(this.$endTimeInput, 'change', 'updateOccurenceHint');
        this.addListener(this.$occurrenceType, 'change', 'updateOccurenceHint');
        this.addListener(this.$occurrenceTypeStartDateInput, 'change', 'updateOccurenceHint');
        this.addListener(this.$occurrenceTypeEndDateInput, 'change', 'updateOccurenceHint');

        // Update the offset values to send to the server when date/times change
        this.addListener(this.$startDateInput, 'change', 'updateOffsets');
        this.addListener(this.$startTimeInput, 'change', 'updateOffsets');
        this.addListener(this.$endDateInput, 'change', 'updateOffsets');
        this.addListener(this.$endTimeInput, 'change', 'updateOffsets');

        // For some reason the occurence toggle isn't working...
        this.addListener(this.$occurrenceType, 'change', 'onToggleChange');

        // Trigger immediately (even if not using)
        this.$startDateInput.trigger('change');
        this.$endDateInput.trigger('change');
        this.$occurrenceType.trigger('change');
    },

    toggleSessionCapacityEdit(e) {
        if (this.$sessionCapacityInput.prop('readOnly')) {
            this.$sessionCapacityInput.prop('readOnly', false);
            this.$sessionCapacityInput.prop('placeholder', '');
            this.$sessionCapacityInput.removeClass('disabled');

            this.$sessionCapacityEditBtn.attr('data-icon', 'remove');

            if (this.savedSessionCapacity) {
                this.$sessionCapacityInput.val(this.savedSessionCapacity);
            } else {
                this.$sessionCapacityInput.val('');
            }
        } else {
            this.$sessionCapacityInput.prop('readOnly', true);
            this.$sessionCapacityInput.prop('placeholder', Craft.t('events', 'auto'));
            this.$sessionCapacityInput.addClass('disabled');

            this.$sessionCapacityEditBtn.attr('data-icon', 'edit');

            this.$sessionCapacityInput.val('');
        }

        this.$sessionCapacityInput.trigger('input').trigger('change');
    },

    updateOffsets(e) {
        // Get the new start and end date/times
        let startDate = this.getDate(this.$startDate);
        let endDate = this.getDate(this.$endDate);

        // Without both dates there's nothing to move the other occurrences by, even if they were changed before one was cleared
        if (!startDate || !endDate) {
            this.$startDateOffsetInput.val(0);
            this.$endDateOffsetInput.val(0);

            return;
        }

        // Offset in seconds, as the change to the date and time shown, so a move across a daylight saving change
        // doesn't shift the other occurrences by an hour
        const startOffset = Math.floor(this.getWallClockDifference(this.currentStartDate, startDate) / 1000);
        const endOffset = Math.floor(this.getWallClockDifference(this.currentEndDate, endDate) / 1000);

        this.$startDateOffsetInput.val(startOffset);
        this.$endDateOffsetInput.val(endOffset);
    },

    onToggleChange(e) {
        if ($(e.target).prop('checked') && $(e.target).val() === 'custom') {
            this.$container.find('.apply-changes--custom').removeClass('hidden');
        } else {
            this.$container.find('.apply-changes--custom').addClass('hidden');
        }

        // Which fields aren't copied only matters when changing several occurrences
        const occurrenceType = this.$container.find('.occurrence-range-field input:checked').val();
        this.$container.find('.occurrence-range-notice').toggleClass('hidden', occurrenceType === 'single');
    },

    updateOccurenceHint(e) {
        const $hint = this.$container.find('.occurrence-hint');

        if (!$hint.length) {
            return;
        }

        // Get the new start and end date/times
        let startDate = this.getDate(this.$startDate);
        let endDate = this.getDate(this.$endDate);

        if (!startDate || !endDate) {
            $hint.addClass('hidden');
            $hint.find('.hint-text').text('');

            return;
        }

        // Calculate the differences
        let startDiff = this.getWallClockDifference(this.currentStartDate, startDate);
        let endDiff = this.getWallClockDifference(this.currentEndDate, endDate);

        let startMessage = this.getDifferenceMessage(startDiff, 'start');
        let endMessage = this.getDifferenceMessage(endDiff, 'finish');

        // Construct the final hint message
        let hintMessage = '';
        let occurrenceText = '';

        // Determine the occurrence type
        const occurrenceType = this.$container.find('.occurrence-range-field input:checked').val();

        switch (occurrenceType) {
            case 'single':
                occurrenceText = Craft.t('events', 'This occurrence');
                break;
            case 'all':
                occurrenceText = Craft.t('events', 'All occurrences');
                break;
            case 'future':
                occurrenceText = Craft.t('events', 'This and all future occurrences');
                break;
            case 'custom':
                let customStart = this.getDate(this.$container.find('[data-attribute="occurrence-range-start-date"]'));
                let customEnd = this.getDate(this.$container.find('[data-attribute="occurrence-range-end-date"]'));

                if (customStart && customEnd) {
                    let userLocale = navigator.language || 'default';

                    occurrenceText = Craft.t('events', 'All occurrences between {start} and {end}', {
                        start: customStart.toLocaleString(userLocale, {
                            year: 'numeric',
                            month: 'long',
                            day: '2-digit',
                            hour: 'numeric',
                            minute: '2-digit',
                            hour12: true,
                        }),
                        end: customEnd.toLocaleString(userLocale, {
                            year: 'numeric',
                            month: 'long',
                            day: '2-digit',
                            hour: 'numeric',
                            minute: '2-digit',
                            hour12: true,
                        }),
                    });
                } else {
                    hintMessage = '';
                }

                break;
            default:
                occurrenceText = Craft.t('events', 'This occurrence');
        }

        if (occurrenceText && startMessage && endMessage) {
            hintMessage = Craft.t('events', '{occurrenceText} will now {startMessage} and {endMessage}.', {
                occurrenceText: occurrenceText,
                startMessage: startMessage,
                endMessage: endMessage,
            });
        } else if (occurrenceText && startMessage) {
            hintMessage = Craft.t('events', '{occurrenceText} will now {startMessage}.', {
                occurrenceText: occurrenceText,
                startMessage: startMessage,
            });
        } else if (occurrenceText && endMessage) {
            hintMessage = Craft.t('events', '{occurrenceText} will now {endMessage}.', {
                occurrenceText: occurrenceText,
                endMessage: endMessage,
            });
        }

        (hintMessage === '') ? $hint.addClass('hidden') : $hint.removeClass('hidden');

        $hint.find('.hint-text').text(hintMessage);
    },

    updateWeekRepeatOptions(e) {
        let startDate = this.getDate(this.$startDate);

        if (!startDate) {
            return;
        }

        // Get the day of the week (0 = Sunday, 1 = Monday, ..., 6 = Saturday)
        let dayOfWeekIndex = startDate.getDay();

        // Map index to day name as per your checkbox values (e.g., "sunday", "monday")
        const dayNames = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        let dayName = dayNames[dayOfWeekIndex];

        // Find the checkboxes for weekly repeat days
        this.$weeklyRepeatCheckboxes = this.$container.find('[data-attribute="frequency-data-weekly-repeat-days"] input[type="checkbox"]');

        if (!this.$weeklyRepeatCheckboxes.length) {
            return;
        }

        // Remove the change listener from all checkboxes to reset their state
        this.$weeklyRepeatCheckboxes.off('change');

        // Find the checkbox that matches the newly selected day
        let $checkboxToEnforce = this.$weeklyRepeatCheckboxes.filter(`[value="${dayName}"]`);

        if ($checkboxToEnforce.length) {
            // Check the checkbox for the selected day
            $checkboxToEnforce.prop('checked', true);

            // Add a change listener to this checkbox to prevent unchecking
            $checkboxToEnforce.on('change', function() {
                if (!$(this).prop('checked')) {
                    $(this).prop('checked', true);
                }
            });
        }
    },

    updateMonthRepeatOptions(e) {
        let startDate = this.getDate(this.$startDate);

        if (!startDate) {
            return;
        }

        // Get day of the month (17th, 18th, etc.)
        let dayOfMonth = startDate.getDate();
        let daySuffix = this.getDaySuffix(dayOfMonth);

        // Get the user's locale
        let userLocale = navigator.language || 'default';
        
        // Get day of the week (e.g., "Tuesday")
        let dayOfWeek = startDate.toLocaleString(userLocale, { weekday: 'long' });
        
        // Get the nth occurrence of the day in the month (e.g., "third")
        let ordinalWeek = this.getOrdinalWeek(startDate, userLocale);
        
        // Create options
        let option1 = Craft.t('events', 'On the {date}', { date: `${dayOfMonth}${daySuffix}` });
        let option2 = Craft.t('events', 'On the {date}', { date: `${ordinalWeek} ${dayOfWeek}` });
        
        // Clear existing options and add new ones
        this.$monthlyRepeatSelect = this.$container.find('[data-attribute="frequency-data-monthly-repeat-day"] select');
        
        if (this.$monthlyRepeatSelect.length) {
            $(this.$monthlyRepeatSelect).empty();
            $(this.$monthlyRepeatSelect).append(new Option(option1, 'onDate'));
            $(this.$monthlyRepeatSelect).append(new Option(option2, 'onDay'));
        }
    },

    getWallClockDifference(from, to) {
        // A session without a date yet has nothing to compare
        if (!from || !to) {
            return 0;
        }

        // Compare the dates and times as shown, ignoring any daylight saving change between them
        const wallClock = (date) => Date.UTC(date.getFullYear(), date.getMonth(), date.getDate(), date.getHours(), date.getMinutes(), date.getSeconds());

        return wallClock(to) - wallClock(from);
    },

    getSavedDate($el, attribute) {
        const savedDate = this.$pane.attr(attribute);

        // The form shows the saved date, unless a save was refused and the session's own page is shown again
        if (savedDate === undefined) {
            return this.getDate($el);
        }

        return savedDate ? new Date(savedDate) : null;
    },

    getDate($el) {
        if (!$el || !$el.length) {
            return null;
        }

        const $dateInput = $el.find(dateInputSelector);
        const $timeInput = $el.find(timeInputSelector);

        // Craft uses the browser's own inputs on mobile, without its date and time pickers
        if ($dateInput.attr('type') === 'date') {
            const value = $dateInput.val();

            return value ? new Date(`${value}T${$timeInput.val() || '00:00'}`) : null;
        }

        const date = $dateInput.length ? $dateInput.datepicker('getDate') : null;

        if (!date || !$timeInput.length) {
            return date;
        }

        // The time picker can't read times in Canadian French, such as `10 h 00`
        const [, hours, minutes] = $timeInput.val().match(/^(\d+)\s*h\s*(\d+)$/) || [];

        if (hours) {
            date.setHours(hours, minutes);

            return date;
        }

        // Without a time, the session is saved at midnight
        return $timeInput.timepicker('getTime', date) || date;
    },

    getDaySuffix(day) {
        // Helper function to get day suffix (st, nd, rd, th)
        if (day > 3 && day < 21) return 'th';

        switch (day % 10) {
            case 1: return 'st';
            case 2: return 'nd';
            case 3: return 'rd';
            default: return 'th';
        }
    },

    getOrdinalWeek(date, locale) {
        let day = date.getDate();
        let weekNumber = Math.floor((day - 1) / 7) + 1;

        // Create an array of ordinal numbers
        let ordinalNumbers = new Intl.ListFormat(locale, { type: 'unit', style: 'narrow' });
        let ordinals = ['first', 'second', 'third', 'fourth', 'fifth'];
        
        return ordinals[weekNumber - 1];
    },

    getDifferenceMessage: function(diff, type) {
        if (diff === 0) {
            return '';
        }

        let isLater = diff > 0;;

        diff = Math.abs(diff);

        // Convert diff to days, hours, and minutes
        let minutes = Math.floor((diff / (1000 * 60)) % 60);
        let hours = Math.floor((diff / (1000 * 60 * 60)) % 24);
        let days = Math.floor(diff / (1000 * 60 * 60 * 24));

        let parts = [];

        // While this is more duplication, the aim here is to provide as few translatable strings as possible
        // and ensuring that we don't have lots of singular "start" or "later" strings to translate, which are
        // tricky to translate due to their lack of context. However, we keep `day(s)`, `hour(s)`, `minute(s)`
        // as their own strings, because they're contextually easier to translate.
        const items = [];

        if (days > 0) {
            items.push(Craft.t('events', '{num, number} {num, plural, =1{day} other{days}}', { num: days }));
        }

        if (hours > 0) {
            items.push(Craft.t('events', '{num, number} {num, plural, =1{hour} other{hours}}', { num: hours }));
        }

        if (minutes > 0) {
            items.push(Craft.t('events', '{num, number} {num, plural, =1{minute} other{minutes}}', { num: minutes }));
        }

        let diffValues = items[0] || '';

        if (items.length === 2) {
            diffValues = Craft.t('events', '{diff1} and {diff2}', {
                diff1: items[0],
                diff2: items[1]
            });
        } else if (items.length === 3) {
            diffValues = Craft.t('events', '{diff1}, {diff2} and {diff3}', {
                diff1: items[0],
                diff2: items[1],
                diff3: items[2],
            });
        }

        if (type === 'start') {
            if (isLater) {
                parts.push(Craft.t('events', 'start {diff} later', { diff: diffValues }));
            } else {
                parts.push(Craft.t('events', 'start {diff} earlier', { diff: diffValues }));
            }
        } else if (type === 'finish') {
            if (isLater) {
                parts.push(Craft.t('events', 'finish {diff} later', { diff: diffValues }));
            } else {
                parts.push(Craft.t('events', 'finish {diff} earlier', { diff: diffValues }));
            }
        }

        if (parts.length === 2) {
            return Craft.t('events', '{diff1} and {diff2}', {
                diff1: parts[0],
                diff2: items[1],
            });
        }

        return parts.join('');
    },
});


})(jQuery);
