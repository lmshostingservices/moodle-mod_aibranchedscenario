// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Drives the six step authoring wizard, generation polling and node text editing.
 *
 * @module     mod_aibranchedscenario/wizard
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {get_strings as getStrings, get_string as getString} from 'core/str';
import Notification from 'core/notification';
import Toast from 'mod_aibranchedscenario/toast';
import * as Scheme from 'mod_aibranchedscenario/scheme';
import ModalSaveCancel from 'core/modal_save_cancel';
import ModalEvents from 'core/modal_events';

const POLL_INTERVAL = 4000;
const POLL_LIMIT = 150;

// The pictures and the narration keep being made after the scenario text is finished, and
// a long scenario can be forty clips. Ten seconds between readings, for up to twenty
// minutes - slow enough not to hammer the service, often enough that the bars move.
const MEDIA_POLL_INTERVAL = 10000;
const MEDIA_POLL_LIMIT = 120;

// Consecutive unreadable answers before the dialog gives up. One is routine - the import
// route writes its job row only when cron starts the task, so "no job yet" is the normal
// first answer - and a single miss must not end a twenty-minute watch.
const MEDIA_POLL_MISSES = 5;


const SELECTORS = {
    root: '[data-region="wizard"]',
    step: '[data-region="step"]',
    steps: '[data-region="steps"]',
    error: '[data-region="error"]',
    loading: '[data-region="loading"]',
    loadingText: '[data-region="loadingtext"]',
    loadingEta: '[data-region="loadingeta"]',
    workSteps: '[data-region="worksteps"]',
    workBar: '[data-region="workbar"]',
    workBarFill: '[data-region="workbarfill"]',
    workPercent: '[data-region="workpercent"]',
    workEta: '[data-region="loadingeta"]',
    workTracks: '[data-region="worktracks"]',
    workClose: '[data-region="workclose"]',
    workNote: '.aibs-worknote',
    topicGroup: '[data-region="topicgroup"]',
    workDialog: '[data-region="workdialog"]',
    sourceCount: '[data-region="sourcecount"]',
    sourceField: '[data-field="sourcecontent"]',
    briefField: '[data-field="brief"]',
    sourceExample: '[data-region="sourceexample"]',
    workLive: '[data-region="worklive"]',
};

/**
 * Wizard controller.
 */
/**
 * Base64 encode a JSON document for transport.
 *
 * The web service takes the definition base64 encoded so that a document
 * containing angle brackets, quotation marks or non-ASCII characters survives the
 * parameter layer byte for byte. btoa() only accepts Latin-1, so the string is
 * converted to UTF-8 bytes first, and the result is wrapped at 64 characters
 * because that is the line length Moodle's PARAM_BASE64 accepts.
 *
 * @param {String} json The JSON document.
 * @return {String} The document, base64 encoded and line wrapped.
 */
/**
 * The JSON out of whatever the teacher pasted.
 *
 * An assistant answers with "Here you go:", a fenced code block, and a paragraph of
 * explanation after it. The box asks for the prompt's output, so the prompt's output is what
 * it has to take: the fences come off and the outermost object is what is sent.
 *
 * @param {String} text What was pasted.
 * @returns {String} The JSON, or the text unchanged when none can be found.
 */
const definitionFrom = (text) => {
    let out = (text || '').trim();
    // ```json ... ``` , ``` ... ``` , or a stray fence on one side only.
    out = out.replace(/^`{3,}[a-zA-Z]*\s*/, '').replace(/`{3,}\s*$/, '').trim();
    const first = out.indexOf('{');
    const last = out.lastIndexOf('}');
    if (first > -1 && last > first) {
        out = out.slice(first, last + 1);
    }
    return out;
};

const encodeDefinition = (json) => {
    const bytes = new TextEncoder().encode(json);
    let binary = '';
    bytes.forEach((byte) => {
        binary += String.fromCharCode(byte);
    });
    return window.btoa(binary).match(/.{1,64}/g).join('\n');
};

class Wizard {

    /**
     * Create a controller bound to a wizard root element.
     *
     * @param {HTMLElement} root The wizard root element.
     */
    constructor(root) {
        this.root = root;
        this.cmid = parseInt(root.dataset.cmid, 10);
        // Which stored rung this writes. Always one: an activity is one scenario, and the
        // storage layer keeps the key because the tables and the backup format are written
        // that way. Sent on the calls that write or publish, so those services need no
        // special case for a plugin that once held three.
        this.tier = parseInt(root.dataset.tier, 10) || 1;
        this.step = 1;
        this.stepCount = root.querySelectorAll(SELECTORS.step).length;
        this.strings = {};
        this.busy = false;
        this.leaving = false;
        this.dirty = false;
    }

    /**
     * Load strings and bind events.
     *
     * @returns {Promise} Resolves once the wizard is ready.
     */
    async init() {
        const keys = [
            'saved', 'generationqueued', 'generationrunning', 'generationready',
            'published', 'error:generic', 'nosuggestion', 'unsavedchanges',
            'fillingfields', 'promptcopied', 'restore:nothing', 'mediaqueued',
            'work:checking', 'work:saving', 'work:media', 'work:reading', 'work:filling',
            'work:writing', 'work:done', 'worknote', 'work:buildingtitle', 'work:leavenote',
            // Used by publish() and never loaded, so the dialog kept the previous
            // operation's title and the step row rendered the literal "undefined".
            'work:publishing', 'work:readysave', 'work:topup',
            'sourcecount:thin', 'sourcecount:good', 'sourcecount:long', 'usedexample',
            'error:importnotjson', 'error:topiclimit',
        ];
        const values = await getStrings(keys.map((key) => ({key, component: 'mod_aibranchedscenario'})));
        keys.forEach((key, index) => {
            this.strings[key] = values[index];
        });

        // An import hands the media to a background task, so the review page it lands on
        // has no pictures and no sound until cron has run. Saying so is the difference
        // between "it is still being made" and "it is broken", and the page said nothing.
        const queued = Number(new URL(window.location.href).searchParams.get('media') || 0);
        if (queued > 0) {
            Toast.show(this.strings.mediaqueued.replace('{$a}', String(queued)), 'info');
        }

        this.root.addEventListener('click', (event) => {
            const target = event.target.closest('[data-action]');
            if (!target || !this.root.contains(target)) {
                return;
            }
            event.preventDefault();
            this.handle(target.dataset.action, target);
        });

        this.root.addEventListener('input', (event) => {
            this.dirty = true;
            if (event.target && event.target.matches(SELECTORS.sourceField)) {
                this.sourceCount();
            }
        });
        // Drawn once on load, so a teacher returning to a half-written draft sees where
        // they were rather than a blank line that only appears once they type.
        this.sourceCount();

        // Work in flight blocks the page as firmly as the browser allows. Leaving mid-way
        // through an import abandons a scenario half-written; leaving mid-way through a
        // generation abandons credits that have already been spent.
        window.addEventListener('beforeunload', (event) => {
            // A navigation the wizard performs ITSELF is not someone leaving. Holding the
            // page while work is in flight was right; what it could not tell apart was the
            // learner closing the tab mid-import from the import finishing and sending them
            // to the review step - so a successful save ended in the browser's own "Leave
            // site?" dialog, on top of the dialog the wizard had just shown, asking a
            // teacher to confirm a navigation they never asked for and did not cause.
            if (this.leaving) {
                return undefined;
            }
            if (!this.busy && !this.dirty) {
                return undefined;
            }
            event.preventDefault();
            event.returnValue = '';
            return '';
        });

        // Nothing inside the dialog can be tabbed out of, and nothing outside it can be
        // clicked, while the work is running. A modal that can be tabbed behind is not a
        // modal - it just looks like one.
        document.addEventListener('keydown', (event) => {
            if (!this.busy) {
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                return;
            }
            if (event.key === 'Tab') {
                const dialog = this.root.querySelector(SELECTORS.workDialog);
                if (dialog) {
                    event.preventDefault();
                    dialog.focus();
                }
            }
        }, true);

        this.root.querySelectorAll('[data-group]').forEach((group) => this.syncOther(group));
        this.root.querySelectorAll('[data-topic]').forEach((box) => {
            box.addEventListener('change', () => {
                this.limitTopics(box);
                this.topicCounts();
            });
        });
        this.topicCounts();
        const wanted = parseInt(new URL(window.location.href).searchParams.get('step'), 10);
        this.showStep(wanted >= 1 && wanted <= this.stepCount ? wanted : 1);
        this.watchReadings();
        this.filterSettings();
        this.watchMedia();
        // The start screen is for starting. A teacher coming back to a draft, or arriving
        // on a numbered step from a link, is already past it.
        const box = this.root.querySelector('[data-field="sourcecontent"]');
        const started = (box && box.value.trim() !== '')
            || this.root.querySelector('[data-region="nodes"]') !== null
            || (wanted >= 1 && wanted <= this.stepCount);
        if (started) {
            this.begin(this.step);
        }
        return true;
    }

    /**
     * Route a delegated action.
     *
     * @param {String} action The action name.
     * @param {HTMLElement} element The activated element.
     * @returns {void}
     */
    // eslint-disable-next-line complexity
    handle(action, element) {
        switch (action) {
            case 'topup':
                this.topUp();
                break;
            case 'hidework':
                // The build carries on; only the dialog goes away. Not setBusy(false),
                // which would also re-enable Generate while this loop is still running.
                this.hideWorkDialog();
                break;
            case 'gotostep':
                this.showStep(parseInt(element.dataset.step, 10));
                break;
            case 'next':
                this.showStep(Math.min(this.stepCount, this.step + 1));
                break;
            case 'back':
                this.showStep(Math.max(1, this.step - 1));
                break;
            case 'option':
                this.toggleOption(element);
                if (element.closest('[data-group="industry"]')) {
                    this.filterSettings();
                }
                break;
            case 'save':
                this.save(true);
                break;
            case 'populate':
                this.populate();
                break;
            case 'useexample':
                this.useExample();
                break;
            case 'usebrief':
                this.useBrief(element);
                break;
            case 'suggest':
                this.suggest(element);
                break;
            case 'generate':
                this.generate();
                break;
            case 'publish':
                this.publish();
                break;
            case 'import':
                this.importDefinition();
                break;
            case 'copyprompt':
                this.copyPrompt();
                break;
            case 'restoredraft':
                this.restoreDraft();
                break;
            case 'savenode':
                this.saveNode(element);
                break;
            case 'addcharacter':
                this.addCharacter(element);
                break;
            case 'begin':
                this.begin();
                break;
            case 'route':
                this.chooseRoute(element.dataset.route);
                break;
            default:
                break;
        }
    }

    /**
     * While the pictures and narration are still being made, keep looking.
     *
     * They are made by a background task minutes after the text arrives, on both routes in,
     * and publishing is refused until they are all there. Without this the teacher is left
     * on a page with a disabled button and no way to find out when it opens except pressing
     * F5. Only while the form is clean, so a reload can never take an unsaved edit with it,
     * and it gives up after ten minutes rather than reloading a page nobody is watching.
     *
     * @returns {void}
     */
    /**
     * Paint one run of work: its tick, its count and its bar.
     *
     * @param {String} key scenes, images or narrations.
     * @param {Number} made Finished.
     * @param {Number} wanted Total, or 0 when nothing of this kind is being made.
     * @returns {void}
     */
    workTrack(key, made, wanted) {
        const row = this.root.querySelector(`[data-track="${key}"]`);
        if (!row) {
            return;
        }
        // A kind with nothing to make is not a kind at zero percent - a scenario with no
        // narration showed "0 of 0" and a bar that never moved, which reads as stuck.
        if (!(wanted > 0)) {
            row.hidden = true;
            return;
        }
        row.hidden = false;
        const share = Math.max(0, Math.min(100, Math.round((made / wanted) * 100)));
        const count = row.querySelector(`[data-region="count-${key}"]`);
        const fill = row.querySelector(`[data-region="fill-${key}"]`);
        if (count) {
            count.textContent = `${made} / ${wanted}`;
        }
        if (fill) {
            fill.style.width = share + '%';
        }
        row.classList.toggle('aibs-worktrack-done', made >= wanted);
        row.classList.toggle('aibs-worktrack-doing', made < wanted && made >= 0);
    }

    /**
     * Drive the whole dialog from one status reading.
     *
     * @param {Object} status A get_job_status result.
     * @returns {Promise<Boolean>} True once everything is finished.
     */
    async showBuild(status) {
        const scenes = parseInt(status.nodecount, 10) || 0;
        const images = parseInt(status.images, 10) || 0;
        const imageswanted = parseInt(status.imageswanted, 10) || 0;
        const clips = parseInt(status.narrations, 10) || 0;
        const clipswanted = parseInt(status.narrationswanted, 10) || 0;

        // The scenario text has no count of its own until it exists, so it is shown as one
        // piece of work that is either in hand or finished.
        this.workTrack('scenes', scenes > 0 ? 1 : 0, 1);
        this.workTrack('images', images, imageswanted);
        this.workTrack('narrations', clips, clipswanted);

        const made = (scenes > 0 ? 1 : 0) + images + clips;
        const wanted = 1 + imageswanted + clipswanted;
        await this.workProgress(made, wanted);

        const close = this.root.querySelector(SELECTORS.workClose);
        if (close && scenes > 0) {
            // Only ever reveals it. Hiding it here once meant a dialog raised by the
            // watcher could lose its only control the moment a reading came back thin.
            close.hidden = false;
        }
        return scenes > 0 && images >= imageswanted && clips >= clipswanted;
    }

    /**
     * Watch the pictures and the narration until they are finished.
     *
     * THE PAGE USED TO RELOAD ITSELF EVERY TWENTY SECONDS, up to thirty times, so that a
     * sentence at the foot of the step would be re-rendered with new numbers. Ten minutes
     * of a page jumping under a teacher's hands, losing their scroll position and anything
     * they had typed, to update one line they had to go and find. It asks the service
     * instead, and paints the answer into the dialog.
     *
     * @returns {Promise<void>}
     */
    async watchMedia() {
        if (!this.root.querySelector('[data-region="mediapending"]')) {
            return;
        }
        // WATCHING IS NOT WORKING.
        //
        // setBusy() locks the page, arms the unsaved-changes guard and disables the
        // buttons - all correct for an operation this teacher just started, and all wrong
        // for a build that was already running when they opened the page. They would get
        // "Leave site?" for navigating away from a build that, as the dialog itself says,
        // carries on without them. The dialog is shown directly instead, unlocked.
        this.showWorkDialog(this.strings['work:buildingtitle'], this.strings['work:leavenote']);

        let misses = 0;
        for (let attempt = 0; attempt < MEDIA_POLL_LIMIT; attempt++) {
            // A generation the teacher starts from this page owns the dialog; two loops
            // painting it on two different scales, each able to reload the page from under
            // the other, is worse than not watching at all.
            if (this.busy) {
                this.hideWorkDialog();
                return;
            }
            let status;
            try {
                status = await this.call('get_job_status', {jobid: 0});
                misses = 0;
            } catch (error) {
                // A reading that fails is not a build that failed. The import route in
                // particular queues an adhoc task and writes no job row until cron picks
                // it up, so "no job yet" is the normal first answer here, not an error.
                misses++;
                if (misses >= MEDIA_POLL_MISSES) {
                    this.hideWorkDialog();
                    return;
                }
                await this.wait(MEDIA_POLL_INTERVAL);
                continue;
            }

            // A job that has failed leaves the media incomplete for ever, so without this
            // the page would show this dialog on every load, poll for twenty minutes and
            // never say what went wrong.
            if (status.status === 'error') {
                this.hideWorkDialog();
                this.showError({message: status.errormessage || this.strings['error:generic']});
                this.offerTopup(status);
                return;
            }

            // NOTHING IS MAKING THE REST.
            //
            // The counts alone cannot tell work in progress from work that stopped short,
            // so the page promised the remainder "within a few minutes" for ever while
            // publishing stayed blocked behind two pictures nobody was drawing. When the
            // service says the media is short and no job is running, say so once and offer
            // the one thing that finishes it.
            if (status.stalled) {
                this.hideWorkDialog();
                this.offerTopup(status);
                return;
            }

            let finished = false;
            try {
                finished = await this.showBuild(status);
            } catch (error) {
                // Painting the dialog must never be able to leave it up and the page
                // under it unusable.
                this.hideWorkDialog();
                return;
            }
            if (finished) {
                this.hideWorkDialog();
                if (status.mediamessage) {
                    Toast.show(status.mediamessage, 'info');
                }
                // The reload picks up the controls that open when the media is complete.
                // It is refused while the form is dirty: the teacher may have been editing
                // for the last ten minutes with this dialog hidden, and a reload that
                // clears the flag first is the unsaved-changes guard disarming itself.
                if (this.dirty) {
                    Toast.show(this.strings['work:readysave'], 'info');
                    return;
                }
                this.leaving = true;
                window.location.reload();
                return;
            }
            await this.wait(MEDIA_POLL_INTERVAL);
        }
        this.hideWorkDialog();
    }


    /**
     * Say what is missing, and offer to make it.
     *
     * @param {Object} status A get_job_status result.
     * @returns {void}
     */
    offerTopup(status) {
        const made = (parseInt(status.mediamade, 10) || 0);
        const wanted = (parseInt(status.mediawanted, 10) || 0);
        const short = Math.max(0, wanted - made);
        const note = this.root.querySelector('[data-region="mediapending"]');
        if (note) {
            note.classList.add('aibs-mediastalled');
        }
        const button = this.root.querySelector('[data-action="topup"]');
        if (button) {
            button.hidden = short === 0;
            button.dataset.short = String(short);
        }
        if (short > 0) {
            getString('media:stalled', 'mod_aibranchedscenario', short).then((text) => {
                if (note) {
                    note.textContent = text;
                }
                return text;
            }).catch(() => null);
        }
    }

    /**
     * Ask the service for the pieces that are still missing.
     *
     * @returns {Promise<Boolean>}
     */
    async topUp() {
        this.setBusy(true, this.strings['work:topup'], true);
        try {
            await this.call('topup_media', {keys: [], tier: this.tier});
            // The work is queued, not done: hand the page back to the watcher that knows
            // how to show it being made.
            this.setBusy(false);
            await this.watchMedia();
        } catch (error) {
            this.setBusy(false);
            this.showError(error);
        }
        return true;
    }

    /**
     * Sleep.
     *
     * @param {Number} ms Milliseconds.
     * @returns {Promise} Resolves after the wait.
     */
    wait(ms) {
        return new Promise((resolve) => {
            window.setTimeout(resolve, ms);
        });
    }

    /**
     * Show the work dialog WITHOUT locking the page behind it.
     *
     * @param {String} title What is being made.
     * @param {String} note The line under it.
     * @returns {void}
     */
    showWorkDialog(title, note) {
        const loading = this.root.querySelector(SELECTORS.loading);
        if (loading) {
            loading.hidden = false;
        }
        // THE WAY OUT COMES UP WITH THE DIALOG, not after the first good reading.
        //
        // The close button was revealed by showBuild(), so a first reading that could not
        // be read - the normal case on the import route, where the job row is not written
        // until cron starts the task - left a scrim over the whole page with no control on
        // it at all. The teacher did not start this build; they must always be able to put
        // it away.
        const close = this.root.querySelector(SELECTORS.workClose);
        if (close) {
            close.hidden = false;
        }
        const text = this.root.querySelector(SELECTORS.loadingText);
        if (text && title) {
            text.textContent = title;
        }
        const noteel = this.root.querySelector(SELECTORS.workNote);
        if (noteel && note) {
            noteel.textContent = note;
        }
    }

    /**
     * Put the work dialog away and leave the tracks ready for the next thing.
     *
     * @returns {void}
     */
    hideWorkDialog() {
        const loading = this.root.querySelector(SELECTORS.loading);
        if (loading) {
            loading.hidden = true;
        }
        document.body.classList.remove('aibs-work-locked');
        this.resetWorkTracks();
    }

    /**
     * Hide every track and bar, so the next operation does not open onto this one's.
     *
     * Publishing, autofill and importing all raise the same dialog and none of them makes
     * pictures, so without this they opened showing "Writing the scenario / Drawing the
     * pictures / Recording the narration" with empty counts and bars at nought - which is
     * exactly the stuck-looking state the tracks were added to replace.
     *
     * @returns {void}
     */
    resetWorkTracks() {
        this.root.querySelectorAll('[data-track]').forEach((row) => {
            row.hidden = true;
            row.classList.remove('aibs-worktrack-done', 'aibs-worktrack-doing');
        });
        const bar = this.root.querySelector(SELECTORS.workBar);
        const pct = this.root.querySelector(SELECTORS.workPercent);
        const eta = this.root.querySelector(SELECTORS.workEta);
        [bar, pct, eta].forEach((one) => {
            if (one) {
                one.hidden = true;
            }
        });
        const spinner = this.root.querySelector('.aibs-work-spinner');
        if (spinner) {
            spinner.hidden = false;
        }
        this.workStarted = 0;
        this.workStartedAt = 0;
    }

    /**
     * Leave the start screen and show the steps.
     *
     * @param {*} step
     * @returns {void}
     */
    begin(step) {
        const start = this.root.querySelector('[data-region="start"]');
        const body = this.root.querySelector('[data-region="wizardbody"]');
        if (start) {
            start.hidden = true;
        }
        if (body) {
            body.hidden = false;
        }
        // The step it was asked for, not always the first one. Leaving the start screen
        // used to reset the wizard to step one - so a teacher who pasted a scenario in was
        // sent to the review step by the import, and then immediately dragged back to the
        // paste box by this. The import had worked; the page said it had not.
        this.showStep(step || this.step || 1);
    }

    /**
     * Show one of the two ways of providing content, and hide the other.
     *
     * @param {String} route own or assistant.
     * @returns {void}
     */
    chooseRoute(route) {
        this.root.querySelectorAll('[data-action="route"]').forEach((card) => {
            card.setAttribute('aria-pressed', card.dataset.route === route ? 'true' : 'false');
        });
        this.root.querySelectorAll('[data-route-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.routePanel !== route;
        });
    }

    /**
     * Show only the places the chosen industry actually works in.
     *
     * One list of twelve settings was offered to everybody, so a hospitality scenario chose
     * between a mine site and a hospital ward. Each setting carries the industries it
     * belongs to; this hides the ones that do not. A setting already chosen is never
     * hidden, so a saved draft cannot lose its own answer.
     *
     * @returns {void}
     */
    filterSettings() {
        const industry = this.root.querySelector('[data-group="industry"] [aria-pressed="true"]');
        const key = industry ? industry.dataset.value : '';
        const grid = this.root.querySelector('[data-group="setting"]');
        if (!grid) {
            return;
        }
        let visible = 0;
        grid.querySelectorAll('[data-industries]').forEach((option) => {
            const list = (option.dataset.industries || '').split(' ').filter(Boolean);
            const keep = !key || key === 'other' || option.dataset.value === 'other'
                || option.getAttribute('aria-pressed') === 'true' || list.indexOf(key) >= 0;
            option.hidden = !keep;
            if (keep) {
                visible++;
            }
        });
        // Nothing matched, which would leave an empty row where a question used to be.
        if (!visible) {
            grid.querySelectorAll('[data-industries]').forEach((option) => {
                option.hidden = false;
            });
        }
    }

    /**
     * Reveal the next empty person, and take the button away when there are no more.
     *
     * Four identical empty fieldsets read as four people a teacher was expected to invent,
     * when two is what the format can carry. The rest are here for the scenario that
     * genuinely has four.
     *
     * @param {HTMLElement} button The button pressed.
     * @returns {void}
     */
    addCharacter(button) {
        const hidden = [...this.root.querySelectorAll('.aibs-character-extra[hidden]')];
        if (!hidden.length) {
            return;
        }
        const next = hidden[0];
        next.hidden = false;
        const first = next.querySelector('input');
        if (first) {
            first.focus();
        }
        if (hidden.length === 1 && button) {
            button.hidden = true;
        }
    }

    /**
     * Keep each opening reading's number beside its slider.
     *
     * A slider with no readout cannot be set deliberately: a teacher could see roughly
     * where the handle was and never what the scenario would open on.
     *
     * @returns {void}
     */
    watchReadings() {
        this.root.querySelectorAll('[data-metric-field]').forEach((slider) => {
            const readout = this.root.querySelector(
                '[data-metric-readout="' + slider.dataset.metricField + '"]'
            );
            if (!readout) {
                return;
            }
            const show = () => {
                readout.textContent = slider.value;
            };
            slider.addEventListener('input', show);
            show();
        });
    }

    /**
     * Show one wizard step.
     *
     * @param {Number} step The step number.
     * @returns {void}
     */
    showStep(step) {
        this.step = step;
        this.root.querySelectorAll(SELECTORS.step).forEach((section) => {
            section.hidden = parseInt(section.dataset.step, 10) !== step;
        });
        this.root.querySelectorAll('.aibs-wizard-step').forEach((button) => {
            const value = parseInt(button.dataset.step, 10);
            if (value === step) {
                button.setAttribute('aria-current', 'step');
            } else {
                button.removeAttribute('aria-current');
            }
            button.classList.toggle('aibs-is-complete', value < step);
        });

        // Two primary buttons sat side by side on the last step, one of which had
        // nowhere to go, and Back was offered on the first step where it does nothing.
        const back = this.root.querySelector('[data-action="back"]');
        const next = this.root.querySelector('[data-action="next"]');
        if (back) {
            back.hidden = step === 1;
        }
        if (next) {
            next.hidden = step === this.stepCount;
        }

        this.scrollBelowHeader(this.root);
    }

    /**
     * How much of the top of the viewport the theme has already taken.
     *
     * Sites pin a course banner, a navbar, or both, to the top of the window, so scrolling
     * a step to the top of the viewport put its heading underneath them and the teacher
     * arrived at a step already scrolled past its own title. There is no way to ask a
     * theme how tall its header is, so this measures what is actually painted across the
     * top edge.
     *
     * @returns {Number} Height in pixels to stay clear of.
     */
    stickyOffset() {
        let offset = 0;
        const width = window.innerWidth || document.documentElement.clientWidth;
        const probes = [width * 0.5, width * 0.15, width * 0.85];
        probes.forEach((x) => {
            let found;
            try {
                found = document.elementsFromPoint(Math.round(x), 2) || [];
            } catch (e) {
                found = [];
            }
            found.forEach((element) => {
                if (!element || element === document.body || element === document.documentElement) {
                    return;
                }
                if (this.root.contains(element)) {
                    return;
                }
                const position = window.getComputedStyle(element).position;
                if (position !== 'fixed' && position !== 'sticky') {
                    return;
                }
                const rect = element.getBoundingClientRect();
                if (rect.top <= 2 && rect.bottom > offset) {
                    offset = rect.bottom;
                }
            });
        });
        return Math.min(offset, (window.innerHeight || 800) / 3);
    }

    /**
     * Bring an element to rest just below whatever the theme has pinned to the top.
     *
     * @param {Element} element The element to bring into view.
     * @returns {void}
     */
    scrollBelowHeader(element) {
        if (!element) {
            return;
        }
        const top = element.getBoundingClientRect().top + window.pageYOffset
            - this.stickyOffset() - 16;
        const reduced = window.matchMedia
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        window.scrollTo({top: Math.max(0, top), behavior: reduced ? 'auto' : 'smooth'});
    }

    /**
     * Toggle a single or multi select option.
     *
     * @param {HTMLElement} element The option button.
     * @returns {void}
     */
    toggleOption(element) {
        const group = element.closest('[data-group]');
        if (!group) {
            return;
        }
        const multiple = group.dataset.multiple === '1';
        const pressed = element.getAttribute('aria-pressed') === 'true';
        if (!multiple) {
            group.querySelectorAll('[data-action="option"]').forEach((option) => {
                option.setAttribute('aria-pressed', 'false');
            });
            element.setAttribute('aria-pressed', 'true');
        } else {
            element.setAttribute('aria-pressed', pressed ? 'false' : 'true');
        }
        this.syncOther(group, true);
        this.dirty = true;
    }

    /**
     * Show or hide the detail box that belongs to a group's "Other" option.
     *
     * Choosing Other and moving on sent the service the literal word "other", which
     * tells it nothing. The box asks for the one thing Other is missing, and is only
     * in the way when Other is not the answer.
     *
     * @param {HTMLElement} group The option group.
     * @param {*} focus
     * @returns {void}
     */
    syncOther(group, focus) {
        const detail = this.root.querySelector(`[data-otherfor="${group.dataset.group}"]`);
        if (!detail) {
            return;
        }
        const chosen = group.querySelector('[aria-pressed="true"]');
        const wanted = !!chosen && chosen.dataset.value === 'other';
        const field = detail.closest('.aibs-otherfield') || detail;
        const wasHidden = field.hidden;
        field.hidden = !wanted;
        // Only ever move the caret in response to the click that revealed the box.
        // Called from init() or from a suggestion it would drag the page about, and
        // land a screen reader in a text box instead of at the heading.
        if (wanted && focus && wasHidden) {
            // The box has only just stopped being hidden, and an element with no layout
            // box yet cannot take focus, so this waits for the frame that gives it one.
            window.requestAnimationFrame(() => detail.focus());
        }
    }

    /**
     * Say whether what is in the source box is the right AMOUNT, while it can still change.
     *
     * A scenario is five decisions, and five decisions can carry about five ideas. Under
     * two hundred words there is nothing specific for the writer to build on and the
     * scenario comes back generic; past about twelve hundred, most of what was pasted is
     * read and then not used, because there is nowhere for it to go.
     *
     * Neither of those is discoverable today. A teacher finds out by reading a scenario
     * they have already paid for. The count is the cheapest possible reader for it.
     *
     * Polite by default: it states the number and says nothing else until there is
     * something worth saying.
     *
     * @returns {void}
     */
    sourceCount() {
        const field = this.root.querySelector(SELECTORS.sourceField);
        const region = this.root.querySelector(SELECTORS.sourceCount);
        if (!field || !region) {
            return;
        }
        const words = (field.value.trim().match(/\S+/g) || []).length;
        if (!words) {
            region.textContent = '';
            region.className = 'aibs-sourcecount';
            return;
        }
        let key = 'sourcecount:good';
        let tone = 'aibs-tone-good';
        // The hint above the box asks for 500 to 800 words. A counter that called 210 words
        // "about right" contradicted it on the same screen.
        if (words < 350) {
            key = 'sourcecount:thin';
            tone = 'aibs-tone-warn';
        } else if (words > 1200) {
            key = 'sourcecount:long';
            tone = 'aibs-tone-warn';
        }
        region.textContent = (this.strings[key] || '{$a} words').replace('{$a}', String(words));
        region.className = 'aibs-sourcecount ' + tone;
    }

    /**
     * Put the worked example in the source box.
     *
     * Reading an example and then retyping it is a step nobody should have to take. It
     * replaces rather than appends - the example is a starting point, not something to
     * paste your own content underneath - and the toast says so, because a teacher who
     * generates from the example gets a scenario about a packing line they do not run.
     *
     * @returns {void}
     */
    useExample() {
        const field = this.root.querySelector(SELECTORS.sourceField);
        const example = this.root.querySelector('[data-region="sourceexample"]');
        if (!field || !example) {
            return;
        }
        field.value = example.textContent.trim();
        this.dirty = true;
        this.sourceCount();
        field.focus();
        Toast.show(this.strings.usedexample || '', 'info');
    }

    /**
     * Put one of the three worked directions in the extra-direction box.
     *
     * @param {HTMLElement} element The button, carrying the text it stands for.
     * @returns {void}
     */
    useBrief(element) {
        const field = this.root.querySelector(SELECTORS.briefField);
        if (!field || !element.dataset.text) {
            return;
        }
        field.value = element.dataset.text;
        this.dirty = true;
        field.focus();
    }

    /**
     * Read the current wizard values out of the form controls.
     *
     * @returns {Object} The wizard values.
     */
    collect() {
        const source = {};
        this.root.querySelectorAll('[data-field]').forEach((element) => {
            const name = element.dataset.field;
            // The decision count used to be a select here and is fixed now, so there is
            // no numeric field left to special-case. The server sets it from
            // schema::DECISIONS whatever arrives.
            source[name] = element.value;
        });

        this.root.querySelectorAll('[data-group]').forEach((group) => {
            const name = group.dataset.group;
            const multiple = group.dataset.multiple === '1';
            const chosen = [];
            group.querySelectorAll('[aria-pressed="true"]').forEach((option) => {
                chosen.push(option.dataset.value);
            });
            source[name] = multiple ? chosen : (chosen[0] || '');
        });

        source.characters = [];
        this.root.querySelectorAll('[data-character]').forEach((fieldset) => {
            const character = {};
            fieldset.querySelectorAll('[data-character-field]').forEach((element) => {
                character[element.dataset.characterField] = element.value;
            });
            if (character.name && character.name.trim() !== '') {
                source.characters.push(character);
            }
        });

        source.openingmetrics = {};
        this.root.querySelectorAll('[data-metric-field]').forEach((element) => {
            source.openingmetrics[element.dataset.metricField] = parseInt(element.value, 10);
        });

        // WHAT IT IS ABOUT. Checkboxes rather than the pressed-button groups above, because
        // these are a long grouped list rather than a short row of alternatives, and a
        // checkbox says "more than one is allowed" without having to be told.
        source.topics = [];
        this.root.querySelectorAll('[data-topic]').forEach((box) => {
            if (box.checked) {
                source.topics.push(box.dataset.topic);
            }
        });

        source.principles = [];
        return source;
    }

    /**
     * Two situations is the most that still makes one story.
     *
     * Five decisions cannot serve four subjects: a scenario carrying four of them is four
     * scenarios sharing a spine, and every one of them gets a decision and a half. The
     * third tick is refused at the box rather than silently dropped on save, so the teacher
     * finds out while they are still looking at the list.
     *
     * @param {HTMLElement} box The checkbox just changed.
     */
    limitTopics(box) {
        const chosen = [...this.root.querySelectorAll('[data-topic]')].filter((one) => one.checked);
        if (chosen.length <= 2) {
            return;
        }
        box.checked = false;
        this.showError({message: this.strings['error:topiclimit']});
    }

    /**
     * Call one of the plugin's external functions.
     *
     * @param {String} method The external function name without the component prefix.
     * @param {Object} args The call arguments.
     * @returns {Promise} Resolves with the response.
     */
    call(method, args) {
        return Ajax.call([{
            methodname: 'mod_aibranchedscenario_' + method,
            args: Object.assign({cmid: this.cmid}, args),
        }])[0];
    }

    /**
     * Show or hide the busy indicator.
     *
     * @param {Boolean} busy Whether a request is in flight.
     * @param {String} message Optional status message.
     * @returns {void}
     */
    /**
     * Show or hide the busy indicator.
     *
     * @param {Boolean} busy Whether work is in progress.
     * @param {String} [message] Status text to show.
     * @param {Boolean} [showEta] Whether to show how long this usually takes. Only the
     *     long operations pass this: quoting minutes beside a one-second suggestion
     *     would read as a warning rather than as reassurance.
     * @returns {void}
     */
    setBusy(busy, message, showEta) {
        this.busy = busy;
        const loading = this.root.querySelector(SELECTORS.loading);
        if (loading) {
            loading.hidden = !busy;
        }
        const text = this.root.querySelector(SELECTORS.loadingText);
        if (text && message) {
            text.textContent = message;
        }
        const eta = this.root.querySelector(SELECTORS.loadingEta);
        if (eta) {
            eta.hidden = !(busy && showEta);
        }
        // Import was missing from this list, so "Save and apply" stayed live while the
        // import it had started was still running and a second press queued a second one.
        this.root.querySelectorAll(
            '[data-action="generate"], [data-action="publish"], [data-action="populate"],' +
            ' [data-action="suggest"], [data-action="import"]'
        ).forEach((button) => {
            button.disabled = busy;
        });
        // The page behind the dialog does not scroll while the dialog is up, and the
        // dialog takes focus so a keyboard user is inside it rather than tabbing around a
        // form they cannot use.
        document.body.classList.toggle('aibs-work-locked', Boolean(busy));
        if (busy) {
            const dialog = this.root.querySelector(SELECTORS.workDialog);
            if (dialog) {
                dialog.focus({preventScroll: true});
            }
        } else {
            this.workSteps([]);
            this.resetWorkTracks();
        }
    }

    /**
     * Replace the list of things this job is doing.
     *
     * A spinner and the word "working" tell a teacher that something is happening and
     * nothing about what. These are the actual stages of the job, each one marked as it
     * completes, so a wait of a minute and a half reads as progress rather than as a
     * page that has stopped responding.
     *
     * @param {Array} steps Each {text, state} where state is 'doing', 'done' or 'todo'.
     * @returns {void}
     */
    workSteps(steps) {
        const list = this.root.querySelector(SELECTORS.workSteps);
        if (list) {
            // Hidden only when there is nothing in it. Hardcoding hidden in the template
            // made this whole list dead for sighted users - every caller still filled it,
            // and the stylesheet's [hidden] rule meant nobody ever saw a word.
            list.hidden = !(steps && steps.length);
        }
        if (!list) {
            return;
        }
        list.replaceChildren();
        steps.forEach((step) => {
            const row = document.createElement('li');
            row.className = 'aibs-workstep aibs-workstep-' + (step.state || 'todo');
            const mark = document.createElement('span');
            mark.className = 'aibs-workstep-mark';
            mark.setAttribute('aria-hidden', 'true');
            const text = document.createElement('span');
            text.textContent = step.text;
            row.append(mark, text);
            list.append(row);
        });
        // Announced once, as one line, rather than as a list that a screen reader reads
        // again from the top every time a step changes.
        const live = this.root.querySelector(SELECTORS.workLive);
        const doing = steps.filter((step) => step.state === 'doing')[0];
        if (live && doing) {
            live.textContent = doing.text;
        }
    }

    /**
     * Show an error in the wizard.
     *
     * @param {Object} error The rejected response.
     * @returns {void}
     */
    showError(error) {
        const region = this.root.querySelector(SELECTORS.error);
        if (!region) {
            Notification.exception(error);
            return;
        }
        const message = (error && error.message) ? error.message : this.strings['error:generic'];
        region.textContent = message;
        region.hidden = false;
        this.scrollBelowHeader(region);
        // The region is at the top of a long form. Scrolling to it helps a sighted
        // teacher who is already looking at the page; the toast is for the one who
        // pressed a button at the bottom and is watching that button.
        Toast.show(message, 'error');
    }

    /**
     * Clear the error region.
     *
     * @returns {void}
     */
    clearError() {
        const region = this.root.querySelector(SELECTORS.error);
        if (region) {
            region.hidden = true;
            region.textContent = '';
        }
    }

    /**
     * Save the wizard values.
     *
     * @param {Boolean} announce Whether to confirm the save to the author.
     * @returns {Promise} Resolves once saved.
     */
    async save(announce) {
        this.clearError();
        try {
            await this.call('save_source', {source: this.collect()});
            this.dirty = false;
            if (announce) {
                Toast.show(this.strings.saved, 'success');
            Notification.addNotification({message: this.strings.saved, type: 'success'});
            }
        } catch (error) {
            this.showError(error);
            return false;
        }
        return true;
    }

    /**
     * Fill the wizard from the pasted source content.
     *
     * @returns {Promise} Resolves once the fields are filled.
     */
    async populate() {
        // Filling the wizard now takes a populate call and up to eight suggestions, so
        // the window in which a teacher can press the button again is long enough that
        // they will. A second press would race the first, writing two different
        // snapshots into the same fields and spending the credits twice.
        if (this.busy) {
            return false;
        }
        this.clearError();
        this.setBusy(true);
        try {
            // The whole of what the teacher has chosen so far goes up, not just the
            // source content, so that a chosen industry shapes everything that comes
            // back rather than being ignored.
            const response = await this.call('populate_wizard', {source: this.collect()});
            this.apply(response.source);
            await this.fillGaps();
            this.dirty = true;
        } catch (error) {
            this.showError(error);
        } finally {
            this.setBusy(false);
        }
        return true;
    }

    /**
     * Fill any field the populate response left empty.
     *
     * Populate answers with the shape shared by the other LMS Labs plugins, which
     * covers a handful of the wizard's fields and none of its pickers. Rather than
     * leave a teacher to choose a setting, an atmosphere, the complications and the
     * stakes by hand, whatever is still empty afterwards is asked for one field at a
     * time. Fields already carrying a value are never touched, so a considered answer
     * is not overwritten and a second press costs nothing for what is already filled.
     *
     * @returns {Promise} Resolves once every empty field has been attempted.
     */
    async fillGaps() {
        const empty = this.emptyFields();
        if (!empty.length) {
            return true;
        }

        // Small batches: enough to keep the wait short, few enough that a slow service
        // is not hit with fourteen requests at once.
        const batch = 4;
        for (let i = 0; i < empty.length; i += batch) {
            const slice = empty.slice(i, i + batch);
            this.setBusy(true, this.strings.fillingfields);
            // This route has real progress to report - it walks the empty fields in
            // batches - so it reports it rather than showing one unchanging spinner for
            // the length of the run.
            this.workSteps([
                {text: this.strings['work:reading'], state: 'done'},
                {
                    text: this.strings['work:filling'] + ' ('
                        + Math.min(i + slice.length, empty.length) + '/' + empty.length + ')',
                    state: 'doing',
                },
            ]);
            const source = this.collect();
            const answers = await Promise.all(slice.map((field) =>
                this.call('suggest_field', {field: field, source: source})
                    .then((response) => ({field: field, response: response}))
                    .catch((error) => ({field: field, error: error}))
            ));
            let failure = null;
            answers.forEach((answer) => {
                if (answer.error) {
                    failure = failure || answer.error;
                    return;
                }
                this.applySuggestion(answer.field, answer.response);
            });
            // Swallowing these left a teacher looking at a half-filled wizard with no
            // idea why. The commonest cause is the daily quota, and once that is reached
            // every remaining request would fail too, so the run stops and says so.
            if (failure) {
                this.showError(failure);
                return false;
            }
        }
        return this.fillCharacters();
    }

    /** @type {Number} How many people a scenario is given when nobody has been named. */
    static get CHARACTER_TARGET() {
        return 2;
    }

    /**
     * Give the scenario people to be difficult with.
     *
     * One request returns one person, so asking once filled Character 1 and left the
     * rest blank. These have to be asked for one at a time rather than in a batch: each
     * request carries the people already named, which is the only thing stopping the
     * service from offering the same person again.
     *
     * Two is the target rather than the four slots on the page. A scene with the learner
     * and two others is as many as an illustration can hold and as many as a five
     * decision scenario can give anything to do; the remaining slots are there for a
     * teacher who wants them.
     *
     * @returns {Promise} Resolves once the scenario has people, or the service refuses.
     */
    async fillCharacters() {
        for (let attempt = 0; attempt < Wizard.CHARACTER_TARGET; attempt++) {
            const source = this.collect();
            const named = Array.isArray(source.characters) ? source.characters.length : 0;
            if (named >= Wizard.CHARACTER_TARGET || named >= this.characterSlots()) {
                return true;
            }
            let response;
            try {
                response = await this.call('suggest_field', {field: 'characterfull', source: source});
            } catch (error) {
                this.showError(error);
                return false;
            }
            if (!this.applyCharacter(response.suggestion || '')) {
                // Nothing usable came back. Asking again would spend another credit on
                // the same answer.
                return true;
            }
        }
        return true;
    }

    /**
     * How many character slots the page offers.
     *
     * @returns {Number} The slot count.
     */
    characterSlots() {
        return this.root.querySelectorAll('[data-character]').length;
    }

    /**
     * Which of the fields worth filling are still empty.
     *
     * @returns {Array} Field names, in the order the wizard presents them.
     */
    emptyFields() {
        const order = [
            'title', 'audience', 'industry', 'setting', 'atmosphere', 'openingsituation',
            'centralproblem', 'whyhard', 'stakes', 'participantrole',
        ];
        const current = this.collect();
        return order.filter((field) => {
            const value = current[field];
            if (Array.isArray(value)) {
                return value.length === 0;
            }
            if (typeof value === 'undefined' || String(value).trim() === '') {
                return true;
            }
            // Every single-choice picker is rendered with a schema default already
            // pressed, so "has a value" does not mean "somebody chose it". Treating a
            // default as an answer is what made industry, setting and atmosphere
            // impossible to fill.
            const group = this.root.querySelector(`[data-group="${field}"]`);
            return !!group && group.dataset.default === String(value);
        });
    }

    /**
     * Write one suggestion into the control it belongs to.
     *
     * @param {String} field The field the suggestion is for.
     * @param {Object} response The web service response.
     * @param {*} replace
     * @returns {void}
     */
    applySuggestion(field, response, replace) {
        const group = this.root.querySelector(`[data-group="${field}"]`);
        if (group) {
            // A picker is answered with option keys. The route returns them in `values`;
            // a model answering in text returns them comma separated, which is what the
            // field's specification asks for.
            const wanted = (response.values && response.values.length)
                ? response.values
                : String(response.suggestion || '').split(',').map((v) => v.trim()).filter(Boolean);
            const options = Array.from(group.querySelectorAll('[data-action="option"]'));
            const known = options.map((option) => option.dataset.value);
            const hits = wanted.filter((value) => known.indexOf(value) >= 0);
            // Nothing recognisable came back. Leaving the group alone is the only safe
            // move: clearing it would take away a choice the teacher had made.
            if (!hits.length) {
                return;
            }
            const multiple = group.dataset.multiple === '1';
            const chosen = multiple ? hits : hits.slice(0, 1);
            options.forEach((option) => {
                option.setAttribute('aria-pressed', chosen.indexOf(option.dataset.value) >= 0 ? 'true' : 'false');
            });
            this.syncOther(group);
            return;
        }

        const input = this.root.querySelector(`[data-field="${field}"]`);
        if (input && response.suggestion) {
            input.value = response.suggestion;
        } else if (input && !response.suggestion && !replace) {
            Toast.show(this.strings.nosuggestion, 'info');
            Notification.addNotification({message: this.strings.nosuggestion, type: 'info'});
        }
    }

    /**
     * Fill the first empty character from a single suggestion.
     *
     * The brief sent with the request asks for the four parts on one line separated by
     * vertical bars, so this splits on that rather than guessing at prose.
     *
     * @param {String} suggestion The suggested character.
     * @returns {Boolean} Whether a slot was filled.
     */
    applyCharacter(suggestion) {
        const parts = suggestion.split('|').map((part) => part.trim()).filter((part) => part !== '');
        // The brief asks for five bar-separated parts. A model that answers in prose
        // instead would otherwise have its whole sentence written into the name field
        // and stored as a person's name.
        if (parts.length < 2) {
            return false;
        }
        const keys = ['name', 'role', 'trait', 'appearance', 'gender'];
        const fieldsets = this.root.querySelectorAll('[data-character]');
        for (const fieldset of fieldsets) {
            const name = fieldset.querySelector('[data-character-field="name"]');
            if (name && name.value.trim() !== '') {
                continue;
            }
            keys.forEach((key, index) => {
                const element = fieldset.querySelector(`[data-character-field="${key}"]`);
                if (!element || !parts[index]) {
                    return;
                }
                if (key === 'gender') {
                    // A select, not a text box: anything that is not one of its values is
                    // left unset rather than written in and silently dropped later. The
                    // spellings are matched loosely because a model writes "Female" and
                    // "woman" as readily as "female", and a value dropped here takes the
                    // person's gender out of the picture brief further down.
                    const value = parts[index].toLowerCase().trim();
                    const known = {
                        male: 'male', m: 'male', man: 'male', boy: 'male',
                        female: 'female', f: 'female', woman: 'female', girl: 'female',
                        'non-binary': 'non-binary', nonbinary: 'non-binary',
                        'non binary': 'non-binary', nb: 'non-binary', enby: 'non-binary'
                    };
                    element.value = known[value] || '';
                    return;
                }
                element.value = parts[index];
            });
            return true;
        }
        return false;
    }

    /**
     * Write a set of wizard values back into the form controls.
     *
     * @param {Object} source The wizard values.
     * @returns {void}
     */
    apply(source) {
        this.root.querySelectorAll('[data-field]').forEach((element) => {
            const name = element.dataset.field;
            if (Object.prototype.hasOwnProperty.call(source, name) && source[name] !== '') {
                element.value = source[name];
            }
        });

        this.root.querySelectorAll('[data-group]').forEach((group) => {
            const name = group.dataset.group;
            if (!Object.prototype.hasOwnProperty.call(source, name)) {
                return;
            }
            const wanted = Array.isArray(source[name]) ? source[name] : [source[name]];
            group.querySelectorAll('[data-action="option"]').forEach((option) => {
                option.setAttribute('aria-pressed', wanted.indexOf(option.dataset.value) >= 0 ? 'true' : 'false');
            });
            this.syncOther(group);
        });

        if (Array.isArray(source.characters)) {
            this.root.querySelectorAll('[data-character]').forEach((fieldset, index) => {
                const character = source.characters[index];
                if (!character) {
                    return;
                }
                fieldset.querySelectorAll('[data-character-field]').forEach((element) => {
                    const key = element.dataset.characterField;
                    if (character[key]) {
                        element.value = character[key];
                    }
                });
            });
        }

        if (source.openingmetrics) {
            this.root.querySelectorAll('[data-metric-field]').forEach((element) => {
                const key = element.dataset.metricField;
                if (typeof source.openingmetrics[key] === 'number') {
                    element.value = source.openingmetrics[key];
                }
            });
        }
    }

    /**
     * Ask the service to suggest one field.
     *
     * @param {HTMLElement} element The suggest button.
     * @returns {Promise} Resolves once the suggestion is applied.
     */
    async suggest(element) {
        const fields = String(element.dataset.suggest || '').split(',')
            .map((name) => name.trim()).filter((name) => name !== '');
        if (!fields.length) {
            return false;
        }
        // A Suggest button sits under one box but belongs to the whole step. Rewriting
        // the central problem and leaving the complications and the stakes describing
        // the previous idea left the step contradicting itself.
        if (fields.length > 1) {
            return this.suggestFields(fields);
        }
        const field = fields[0];
        this.clearError();
        this.setBusy(true);
        try {
            const response = await this.call('suggest_field', {field: field, source: this.collect()});
            const input = this.root.querySelector('[data-field="' + field + '"]');
            if (input && response.suggestion) {
                input.value = response.suggestion;
                this.dirty = true;
            } else if (!response.suggestion) {
                Toast.show(this.strings.nosuggestion, 'info');
            Notification.addNotification({message: this.strings.nosuggestion, type: 'info'});
            }
        } catch (error) {
            this.showError(error);
        } finally {
            this.setBusy(false);
        }
        return true;
    }

    /**
     * Save the wizard values then queue a generation job and follow it.
     *
     * @returns {Promise} Resolves once generation finishes or fails.
     */
    async generate() {
        this.clearError();
        if (!await this.save(false)) {
            return false;
        }

        // The one button in the product that spends money used to go straight from
        // click to request: no balance, no estimate, and no warning that it replaces a
        // draft somebody may have spent an hour editing.
        if (!await this.confirmGeneration()) {
            return false;
        }

        this.workStarted = 0;
        this.workStartedAt = 0;
        this.setBusy(true, this.strings.generationqueued, true);
        this.workSteps([
            {text: this.strings.generationqueued, state: 'doing'},
            {text: this.strings['work:writing'], state: 'todo'},
            {text: this.strings['work:media'], state: 'todo'},
        ]);
        try {
            const queued = await this.call('queue_generation', {tier: this.tier});
            await this.poll(queued.jobid);
        } catch (error) {
            this.setBusy(false);
            this.showError(error);
        }
        return true;
    }

    /**
     * Ask before spending credits, and say what the run will cost.
     *
     * @returns {Promise} Resolves true when the teacher confirms.
     */
    async confirmGeneration() {
        let plan;
        try {
            plan = await this.call('get_generation_plan', {});
        } catch (error) {
            // The estimate is a courtesy. Losing it should not stop a teacher who has
            // decided to generate, but the warning about replacing a draft still holds.
            //
            // IT SAYS SO NOW. This swallowed the failure silently, and the price, the
            // balance and the allowance simply were not on the dialogue - which looks
            // exactly like a build that was never asked to show them. The estimate call
            // was in fact throwing a fatal every single time, on a method that had been
            // renamed, and nothing anywhere said a word: the one dialogue in the product
            // that exists to say what a teacher is about to spend had been blank for as
            // long as the name was wrong. A degradation that cannot be seen is a fault
            // that cannot be reported.
            plan = null;
        }

        const lines = [];
        if (plan) {
            // The price comes first, because it is the thing a teacher is deciding about.
            lines.push(await getString('confirmgenerate:price', 'mod_aibranchedscenario', {
                price: plan.price,
                images: plan.images,
                narrations: plan.narrations,
            }));
            // Deliberately carries no credit figure of its own: the price above is the
            // number that is deducted, and a second, smaller credit number beside it read
            // as a contradiction rather than as extra detail.
            lines.push(await getString('confirmgenerate:cost', 'mod_aibranchedscenario', {
                scenes: plan.scenes,
                images: plan.images,
            }));
            if (plan.balanceknown && !plan.unlimited && !(plan.byok && plan.estimate === 0)) {
                lines.push(await getString('confirmgenerate:balance', 'mod_aibranchedscenario', plan.credits));
            }
            if (plan.allowancelimited && plan.allowanceremaining < plan.estimate) {
                lines.push(await getString('confirmgenerate:allowance', 'mod_aibranchedscenario',
                    plan.allowanceremaining));
            }
            if (plan.replacesdraft) {
                lines.push(await getString('confirmgenerate:replaces', 'mod_aibranchedscenario'));
            }
        } else {
            lines.push(await getString('confirmgenerate:noestimate', 'mod_aibranchedscenario'));
            lines.push(await getString('confirmgenerate:replaces', 'mod_aibranchedscenario'));
        }

        const modal = await ModalSaveCancel.create({
            title: await getString('confirmgenerate:title', 'mod_aibranchedscenario'),
            body: lines.map((line) => `<p>${line}</p>`).join(''),
        });
        modal.setSaveButtonText(await getString('generatescenario', 'mod_aibranchedscenario'));

        return new Promise((resolve) => {
            modal.getRoot().on(ModalEvents.save, () => resolve(true));
            modal.getRoot().on(ModalEvents.hidden, () => {
                modal.destroy();
                resolve(false);
            });
            modal.show();
        });
    }

    /**
     * Put back the working copy the last generation replaced.
     *
     * @returns {Promise} Resolves once the page has been reloaded, or the undo refused.
     */
    async restoreDraft() {
        if (this.busy) {
            return false;
        }
        this.clearError();
        this.setBusy(true);
        try {
            const response = await this.call('restore_draft', {tier: this.tier});
            if (response.restored) {
                this.dirty = false;
                this.leaving = true;
                window.location.reload();
                return true;
            }
            Toast.show(this.strings['restore:nothing'], 'info');
            Notification.addNotification({message: this.strings['restore:nothing'], type: 'info'});
        } catch (error) {
            this.showError(error);
        } finally {
            this.setBusy(false);
        }
        return true;
    }

    /**
     * Say on each closed group how many of its situations are ticked.
     *
     * The six groups are shut when the step opens - 47 situations at once made the step
     * that promises three things two and a bit screens tall. A choice inside a shut group
     * would then be invisible, so the group says it has one, and a group that was opened
     * to make that choice is left open.
     *
     * @returns {void}
     */
    topicCounts() {
        this.root.querySelectorAll(SELECTORS.topicGroup).forEach((group) => {
            const chosen = group.querySelectorAll('[data-topic]:checked').length;
            const readout = group.querySelector('[data-region="groupcount"]');
            if (readout) {
                readout.textContent = chosen > 0 ? String(chosen) : '';
            }
            group.classList.toggle('aibs-topicgroup-has', chosen > 0);
            group.querySelectorAll('[data-topic]').forEach((box) => {
                const row = box.closest('.aibs-topic');
                if (row) {
                    row.classList.toggle('aibs-topic-chosen', box.checked);
                }
            });
            if (chosen > 0) {
                group.open = true;
            }
        });
    }

    /**
     * Move the bar, the percentage and the time remaining.
     *
     * @param {Number} made Pieces finished.
     * @param {Number} wanted Pieces to make.
     * @returns {void}
     */
    async workProgress(made, wanted) {
        const bar = this.root.querySelector(SELECTORS.workBar);
        const fill = this.root.querySelector(SELECTORS.workBarFill);
        const pct = this.root.querySelector(SELECTORS.workPercent);
        const eta = this.root.querySelector(SELECTORS.workEta);
        if (!bar || !fill) {
            return;
        }
        if (!(wanted > 0)) {
            bar.hidden = true;
            if (pct) {
                pct.hidden = true;
            }
            return;
        }
        const share = Math.max(0, Math.min(100, Math.round((made / wanted) * 100)));
        bar.hidden = false;
        const spinner = this.root.querySelector('.aibs-work-spinner');
        if (spinner) {
            spinner.hidden = true;
        }
        bar.setAttribute('aria-valuenow', String(share));
        fill.style.width = share + '%';
        if (pct) {
            pct.hidden = false;
            pct.textContent = await getString('work:percent', 'mod_aibranchedscenario',
                {percent: share, made: made, wanted: wanted});
        }

        // HOW LONG IS LEFT, measured rather than guessed. A run on a busy service and a run
        // on a quiet one are minutes apart, so the rate comes from this run: nothing is
        // claimed until two pieces have actually arrived and there is a rate to divide by.
        if (!this.workStarted) {
            this.workStarted = Date.now();
            this.workStartedAt = made;
        }
        const done = made - this.workStartedAt;
        const elapsed = (Date.now() - this.workStarted) / 1000;
        if (eta) {
            if (done >= 2 && elapsed > 5 && made < wanted) {
                const perPiece = elapsed / done;
                const left = Math.round((perPiece * (wanted - made)) / 60);
                eta.hidden = false;
                // "Nearly there" is a claim about how much is left, not how fast the last
                // few arrived. A burst of quick pieces early on rounded the estimate to
                // under a minute and put "Nearly there" over a bar sitting at 40%.
                const minutes = Math.max(1, left);
                if (left <= 1 && share >= 75) {
                    eta.textContent = await getString('work:underaminute',
                        'mod_aibranchedscenario');
                } else {
                    // "About 1 minutes left" is the kind of thing nobody fixes and
                    // everybody notices.
                    eta.textContent = minutes === 1
                        ? await getString('work:minuteleft', 'mod_aibranchedscenario')
                        : await getString('work:minutesleft', 'mod_aibranchedscenario', minutes);
                }
            } else if (made >= wanted) {
                eta.hidden = true;
            }
        }
    }

    /**
     * What is actually being made, counted, for the progress dialog.
     *
     * The dialog said "writing" and then "media" and stopped there, so a teacher watching a
     * forty-clip scenario had three lines that never changed for several minutes and no way
     * to tell a slow run from a stuck one. get_job_status already returns the scene count
     * and the made-of-wanted media counts - nothing new had to be asked for, the page just
     * was not reading them.
     *
     * @param {Object} status A get_job_status result.
     * @param {String} phase queued, writing or media.
     * @returns {Promise<Array>} Steps for workSteps().
     */
    async progressSteps(status, phase) {
        const scenes = parseInt(status.nodecount, 10) || 0;
        const made = parseInt(status.mediamade, 10) || 0;
        const wanted = parseInt(status.mediawanted, 10) || 0;

        const written = scenes > 0
            ? await getString('work:scenesdone', 'mod_aibranchedscenario', scenes)
            : this.strings['work:writing'];

        let media = this.strings['work:media'];
        if (wanted > 0) {
            media = made >= wanted
                ? await getString('work:mediadone', 'mod_aibranchedscenario', wanted)
                : await getString('work:mediaof', 'mod_aibranchedscenario', {made: made, wanted: wanted});
        }

        await this.workProgress(made, wanted);

        return [
            {text: this.strings.generationqueued, state: 'done'},
            {
                text: written,
                state: phase === 'writing' ? 'doing' : 'done',
            },
            {
                text: media,
                // eslint-disable-next-line no-nested-ternary
                state: phase === 'media' ? 'doing' : (phase === 'writing' ? 'todo' : 'done'),
            },
        ];
    }

    /**
     * Poll a generation job until it finishes.
     *
     * @param {Number} jobid The job identifier.
     * @returns {Promise} Resolves once the job leaves the queue.
     */
    async poll(jobid) {
        for (let attempt = 0; attempt < POLL_LIMIT; attempt++) {
            await new Promise((resolve) => {
                window.setTimeout(resolve, POLL_INTERVAL);
            });
            let status;
            try {
                status = await this.call('get_job_status', {jobid: jobid});
            } catch (error) {
                this.setBusy(false);
                this.showError(error);
                return false;
            }
            if (status.status === 'running') {
                this.setBusy(true, this.strings.generationrunning, true);
                // Which phase it is in is told by whether there are scenes yet: the service
                // writes the scenario first and only then has anything to illustrate.
                const phase = (parseInt(status.nodecount, 10) || 0) > 0 ? 'media' : 'writing';
                this.workSteps(await this.progressSteps(status, phase));
            }
            if (status.status === 'ready') {
                // A run where some or all of the images failed used to look identical
                // to a complete one, so the teacher published a revision with gaps.
                if (status.mediamessage) {
                    this.setBusy(false);
                    await Notification.alert(
                        this.strings.generationready,
                        status.mediamessage
                    );
                }
                this.setBusy(true, this.strings.generationready);
                this.workSteps(await this.progressSteps(status, 'done'));
                this.dirty = false;
                this.leaving = true;
                window.location.reload();
                return true;
            }
            if (status.status === 'error') {
                this.setBusy(false);
                this.showError({message: status.errormessage});
                return false;
            }
        }
        this.setBusy(false);
        this.showError({message: this.strings['error:generic']});
        return false;
    }

    /**
     * Publish the working copy.
     *
     * @returns {Promise} Resolves once published.
     */
    async publish() {
        this.clearError();
        this.setBusy(true, this.strings['work:publishing']);
        this.workSteps([{text: this.strings['work:publishing'], state: 'doing'}]);
        try {
            await this.call('publish_scenario', {tier: this.tier});
            this.dirty = false;
            // Publishing ended in a toast that had faded by the time the teacher looked
            // up, on a page that looked exactly as it had before - so the one action that
            // decides whether learners can see anything gave no sign it had happened, and
            // nothing said what to do next. It closes on a stated result and the one step
            // that follows it.
            Notification.addNotification({message: this.strings.published, type: 'success'});
            this.setBusy(false);
            await this.showPublished();
        } catch (error) {
            this.setBusy(false);
            this.showError(error);
        }
        return true;
    }

    /**
     * Say that the scenario is live, and what to do to see it.
     *
     * @returns {Promise} Resolves once the teacher dismisses it.
     */
    async showPublished() {
        // The same modal class the generate confirmation uses, so the two read as one
        // product rather than as two dialogs from different decades. There is nothing to
        // save here, so the save button carries the acknowledgement and the cancel button
        // is taken away - a dialog with two ways to say "fine" is a dialog with one too
        // many buttons.
        const modal = await ModalSaveCancel.create({
            title: await getString('publishdone:title', 'mod_aibranchedscenario'),
            body: `<p>${await getString('publishdone:lead', 'mod_aibranchedscenario')}</p>`,
        });
        modal.setSaveButtonText(await getString('publishdone:close', 'mod_aibranchedscenario'));
        return new Promise((resolve) => {
            modal.getRoot().on(ModalEvents.save, () => modal.hide());
            modal.getRoot().on(ModalEvents.hidden, () => {
                modal.destroy();
                // Declared first, or the wizard's own reload trips the "leave the page?"
                // guard it sets for a teacher closing the tab mid-generation.
                this.leaving = true;
                // Reloaded, because the page is still showing the state before the publish:
                // "Preview as a learner" and the published revision number are rendered by
                // the server, so without this the teacher is told it is live by a dialog and
                // shown a page that says otherwise.
                window.location.reload();
                resolve(true);
            });
            modal.show();
        });
    }

    /**
     * Import a scenario definition pasted as JSON.
     *
     * @returns {Promise} Resolves once the definition is stored or rejected.
     */
    /**
     * Refresh every field a Suggest button covers.
     *
     * These go together or not at all: the answers have to describe one situation, and
     * a picker rewritten to match a central problem that has itself just changed would
     * be describing the previous idea. Unlike the autofill pass, this deliberately
     * replaces values that are already there - the teacher pressed the button.
     *
     * @param {Array} fields Field names.
     * @returns {Promise} Resolves once every field has been attempted.
     */
    async suggestFields(fields) {
        if (this.busy) {
            return false;
        }
        this.clearError();
        this.setBusy(true, this.strings.fillingfields);
        try {
            const source = this.collect();
            const answers = await Promise.all(fields.map((field) =>
                this.call('suggest_field', {field: field, source: source})
                    .then((response) => ({field: field, response: response}))
                    .catch((error) => ({field: field, error: error}))
            ));
            const failure = answers.find((answer) => answer.error);
            answers.forEach((answer) => {
                if (!answer.error) {
                    this.applySuggestion(answer.field, answer.response, true);
                }
            });
            if (failure) {
                this.showError(failure.error);
                return false;
            }
            this.dirty = true;
        } finally {
            this.setBusy(false);
        }
        return true;
    }

    /**
     * Copy a prompt the teacher can paste into ChatGPT or any other assistant.
     *
     * A site without LMS Labs credits, or a teacher who would rather iterate somewhere
     * else, still needs a way in. The prompt describes the definition this plugin
     * imports and carries the teacher's own source content with it, so what comes back
     * pastes straight into the box below.
     *
     * @returns {Promise} Resolves once the prompt is on the clipboard.
     */
    async copyPrompt() {
        const template = this.root.querySelector('[data-region="promptsource"]');
        const content = this.root.querySelector('[data-field="sourcecontent"]');
        if (!template) {
            return false;
        }
        const prompt = template.textContent.trim()
            + '\n\n----- SOURCE CONTENT -----\n\n'
            + (content ? content.value : '');
        try {
            await navigator.clipboard.writeText(prompt);
            Toast.show(this.strings.promptcopied, 'success');
            Notification.addNotification({message: this.strings.promptcopied, type: 'success'});
        } catch (error) {
            // Clipboard access is refused in some browsers and over plain HTTP. Showing
            // the prompt is the fallback: the teacher can still select and copy it.
            template.hidden = false;
        }
        return true;
    }

    async importDefinition() {
        const field = this.root.querySelector('[data-region="import"]');
        if (!field || field.value.trim() === '') {
            return false;
        }
        this.clearError();
        const pasted = definitionFrom(field.value);
        // Said here rather than by the service, because "the request was invalid" for a
        // teacher who pasted a chat reply by mistake is a dead end. The service still
        // validates everything; this only catches what is plainly not a scenario at all.
        if (pasted === '' || pasted.charAt(0) !== '{') {
            this.showError({message: this.strings['error:importnotjson']});
            return true;
        }
        this.setBusy(true, this.strings['work:checking']);
        this.workSteps([
            {text: this.strings['work:checking'], state: 'doing'},
            {text: this.strings['work:saving'], state: 'todo'},
            {text: this.strings['work:media'], state: 'todo'},
        ]);
        try {
            const response = await this.call('import_definition', {
                definition: encodeDefinition(pasted),
                tier: this.tier
            });
            if (response.imported) {
                // The call returns once everything is done, so the stages are marked
                // complete together rather than pretending to have been watched.
                this.workSteps([
                    {text: this.strings['work:checking'], state: 'done'},
                    {text: this.strings['work:saving'], state: 'done'},
                    {text: this.strings['work:media'],
                        state: response.mediaqueued > 0 ? 'done' : 'todo'},
                ]);
                this.dirty = false;
                // The import can succeed and still have something the teacher must read:
                // the media is held when it would take the account past its daily budget,
                // or when a run for this activity is already going. Navigating straight on
                // would replace this page before that message was ever on screen, and the
                // teacher would land on a review page with no pictures and no reason given
                // - which is the exact experience this whole chain of fixes exists to stop.
                // The scenario is imported either way; the page waits.
                if (response.problems) {
                    this.showError({message: response.problems});
                    this.setBusy(false);
                    return true;
                }
                // An import produces a finished scenario, so the teacher belongs at the
                // step where it is reviewed and published rather than back at the top of
                // a wizard they have just bypassed.
                const url = new URL(window.location.href);
                url.searchParams.set('step', String(this.stepCount));
                // The service tells us how many illustrations and clips were queued, and
                // nothing ever read it. So a teacher who pasted a scenario in landed on a
                // review page with no pictures, no sound and no indication that any were
                // coming - the media is made by a background task minutes later. It looked
                // exactly like a scenario that had failed to produce any, which is what it
                // was reported as.
                if (response.mediaqueued > 0) {
                    url.searchParams.set('media', String(response.mediaqueued));
                }
                // The dialog stays up through the navigation. Clearing it first would
                // show the teacher an idle form for the moment before the page changes,
                // which reads as the import having done nothing.
                this.leaving = true;
                window.location.assign(url.toString());
                return true;
            }
            this.showError({message: response.problems});
        } catch (error) {
            this.showError(error);
        }
        this.setBusy(false);
        return true;
    }

    /**
     * Save the edited text of one node.
     *
     * @param {HTMLElement} element The save button inside the node editor.
     * @returns {Promise} Resolves once saved.
     */
    async saveNode(element) {
        const container = element.closest('[data-node]');
        if (!container) {
            return false;
        }
        this.clearError();

        const fields = {};
        container.querySelectorAll('[data-node-field]').forEach((input) => {
            fields[input.dataset.nodeField] = input.value;
        });

        const choices = [];
        container.querySelectorAll('[data-choice]').forEach((fieldset) => {
            const choice = {id: fieldset.dataset.choice};
            fieldset.querySelectorAll('[data-choice-field]').forEach((input) => {
                choice[input.dataset.choiceField] = input.value;
            });
            choices.push(choice);
        });

        element.disabled = true;
        try {
            await this.call('save_node_text', {
                nodeid: container.dataset.node,
                fields: fields,
                choices: choices,
                tier: this.tier,
            });
            Toast.show(this.strings.saved, 'success');
            Notification.addNotification({message: this.strings.saved, type: 'success'});
            // Deliberately not clearing the wizard's dirty flag: this saved one scene,
            // not the wizard. Clearing it here disarmed the unsaved-changes guard for
            // an edit made on an earlier step, which was then lost without a prompt.
        } catch (error) {
            this.showError(error);
        } finally {
            element.disabled = false;
        }
        return true;
    }
}

/**
 * Initialise the wizard on the page.
 *
 * @param {Number} cmid The course module id.
 * @returns {Promise} Resolves once the wizard is ready.
 */
export const init = (cmid) => {
    const root = document.querySelector(SELECTORS.root + '[data-cmid="' + cmid + '"]');
    if (!root || root.dataset.initialised === '1') {
        return Promise.resolve(false);
    }
    root.dataset.initialised = '1';
    Scheme.watch(root);
    const wizard = new Wizard(root);
    return wizard.init();
};
