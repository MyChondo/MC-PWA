/**
 * MC PWA – push notification settings of the current user (stored in Preferences).
 */
define(['views/modal'], (Dep) => {

    // The time is chosen in two lists: a time input follows the language of the browser and may show AM/PM.
    const pad = (number) => String(number).padStart(2, '0');

    const buildTime = (role, value) => {
        const [hour, minute] = /^([01]\d|2[0-3]):([0-5]\d)$/.test(value) ? value.split(':') : ['00', '00'];

        const minutes = [];

        for (let i = 0; i < 60; i += 5) {
            minutes.push(pad(i));
        }

        // A value that is not a multiple of 5 stays selectable.
        if (!minutes.includes(minute)) {
            minutes.push(minute);
            minutes.sort();
        }

        return {
            role: role,
            hourList: Array.from({length: 24}, (_, i) => ({value: pad(i), selected: pad(i) === hour})),
            minuteList: minutes.map(it => ({value: it, selected: it === minute})),
        };
    };

    const readTime = (el, role, fallback) => {
        const hour = el.querySelector(`[data-role="${role}-hour"]`);
        const minute = el.querySelector(`[data-role="${role}-minute"]`);

        return hour && minute ? `${hour.value}:${minute.value}` : fallback;
    };

    const TYPES = ['Assign', 'EmailReceived', 'Message', 'Note', 'MentionInPost', 'System', 'Reminder'];

    return class extends Dep {

        templateContent = `
            <div class="margin-bottom"><strong>{{translate 'Notification types' category='labels'}}</strong></div>
            {{#each typeList}}
                <div class="checkbox"><label>
                    <input type="checkbox" data-role="type" data-name="{{name}}" {{#if checked}}checked{{/if}}>
                    {{label}}
                </label></div>
            {{/each}}
            <hr>
            <div class="checkbox"><label>
                <input type="checkbox" data-role="show-text" {{#if showText}}checked{{/if}}>
                <strong>{{translate 'Show notification text' category='labels'}}</strong>
            </label></div>
            <div class="text-muted small">{{translate 'showTextHint' category='labels'}}</div>
            <details class="small margin-bottom" style="margin-top: 6px">
                <summary style="cursor: pointer">{{translate 'showTextHelpTitle' category='labels'}}</summary>
                <ul class="text-muted" style="padding-left: 18px; margin: 6px 0 0">
                    <li><strong>Android:</strong> {{translate 'showTextHelpAndroid' category='labels'}}</li>
                    <li><strong>iPhone:</strong> {{translate 'showTextHelpIphone' category='labels'}}</li>
                </ul>
                <div class="text-muted" style="margin-top: 4px">{{translate 'showTextHelpNote' category='labels'}}</div>
            </details>
            <hr>
            <div class="checkbox"><label>
                <input type="checkbox" data-role="quiet-enabled" {{#if quietEnabled}}checked{{/if}}>
                <strong>{{translate 'Do not disturb' category='labels'}}</strong>
            </label></div>
            <div class="form-inline margin-bottom">
                {{#each quietList}}
                    {{#if separator}}&ndash;{{else}}
                    <select class="form-control" data-role="{{role}}-hour">
                        {{#each hourList}}<option value="{{value}}" {{#if selected}}selected{{/if}}>{{value}}</option>{{/each}}
                    </select>:<select class="form-control" data-role="{{role}}-minute">
                        {{#each minuteList}}<option value="{{value}}" {{#if selected}}selected{{/if}}>{{value}}</option>{{/each}}
                    </select>
                    {{/if}}
                {{/each}}
            </div>
            <div class="text-muted small">{{translate 'quietHoursHint' category='labels'}}</div>
        `

        setup() {
            this.headerText = this.translate('Push Notification Settings', 'labels');

            this.buttonList = [
                {name: 'save', label: 'Save', style: 'primary'},
                {name: 'cancel', label: 'Cancel'},
            ];

            this.preferences = {};

            this.wait(
                Espo.Ajax.getRequest('Preferences/' + this.getUser().id)
                    .then(data => {
                        this.preferences = data || {};
                    })
            );
        }

        data() {
            const selected = Array.isArray(this.preferences.pwaPushTypes) ? this.preferences.pwaPushTypes : null;

            return {
                typeList: TYPES.map(name => ({
                    name: name,
                    label: this.getLanguage().translateOption(name, 'pwaPushTypes', 'Preferences'),
                    checked: selected === null || selected.includes(name),
                })),
                showText: this.preferences.pwaPushShowText === true,
                quietEnabled: !!this.preferences.pwaQuietHoursEnabled,
                quietList: [
                    buildTime('quiet-start', this.preferences.pwaQuietHoursStart || '22:00'),
                    {separator: true},
                    buildTime('quiet-end', this.preferences.pwaQuietHoursEnd || '07:00'),
                ],
            };
        }

        actionSave() {
            const el = this.element;

            const types = [...el.querySelectorAll('[data-role="type"]:checked')].map(it => it.dataset.name);

            const value = {
                // Everything selected means "the default": types added later are delivered too.
                pwaPushTypes: types.length === TYPES.length ? null : types,
                pwaPushShowText: el.querySelector('[data-role="show-text"]').checked,
                pwaQuietHoursEnabled: el.querySelector('[data-role="quiet-enabled"]').checked,
                pwaQuietHoursStart: readTime(el, 'quiet-start', '22:00'),
                pwaQuietHoursEnd: readTime(el, 'quiet-end', '07:00'),
            };

            this.disableButton('save');

            Espo.Ajax.putRequest('Preferences/' + this.getUser().id, value)
                .then(() => {
                    Espo.Ui.success(this.translate('pushSettingsSaved', 'labels'));

                    this.close();
                })
                .catch(() => this.enableButton('save'));
        }
    };
});
