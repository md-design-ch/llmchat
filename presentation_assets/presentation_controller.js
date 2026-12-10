import { Controller } from '@hotwired/stimulus';

const STAGE_WIDTH = 1600;
const STAGE_HEIGHT = 900;
const CHANNEL_NAME = 'mds-presentation';
const SWIPE_THRESHOLD = 60;
const ROLES = ['admin', 'dispatcher', 'driver', 'partner', 'agent'];

/**
 * Slide deck: fixed 16:9 stage scaled to the window, keyboard / clicker / swipe navigation,
 * deep links (#7), and a presenter window (?view=presenter) kept in sync over BroadcastChannel.
 */
export default class extends Controller {
    static targets = ['viewport', 'stage', 'slide', 'chapter', 'counter', 'progress', 'notes', 'nextTitle', 'timer', 'lens', 'lensButton'];
    static values = { presenter: Boolean, appendixLabel: String };

    connect() {
        this.mainCount = this.slideTargets.findIndex((slide) => slide.hasAttribute('data-appendix'));
        if (this.mainCount < 0) this.mainCount = this.slideTargets.length;
        this.index = this.indexFromHash();
        this.startedAt = Date.now();

        this.channel = 'BroadcastChannel' in window ? new BroadcastChannel(CHANNEL_NAME) : null;
        this.onMessage = (event) => this.receive(event.data);
        this.channel?.addEventListener('message', this.onMessage);

        this.onHashChange = () => this.goto(this.indexFromHash(), { updateHash: false });
        window.addEventListener('hashchange', this.onHashChange);

        this.resizeObserver = new ResizeObserver(() => this.fit());
        this.resizeObserver.observe(this.viewportTarget);

        this.onPointerDown = (event) => { this.pointerStart = { x: event.clientX, y: event.clientY }; };
        this.onPointerUp = (event) => this.swipe(event);
        this.viewportTarget.addEventListener('pointerdown', this.onPointerDown);
        this.viewportTarget.addEventListener('pointerup', this.onPointerUp);

        if (this.presenterValue) {
            this.timerInterval = window.setInterval(() => this.renderTimer(), 1000);
            this.renderTimer();
        }

        this.fit();
        this.goto(this.index, { updateHash: false, broadcast: false });
        this.element.classList.add('is-ready');
    }

    disconnect() {
        this.channel?.close();
        window.removeEventListener('hashchange', this.onHashChange);
        this.resizeObserver?.disconnect();
        this.viewportTarget.removeEventListener('pointerdown', this.onPointerDown);
        this.viewportTarget.removeEventListener('pointerup', this.onPointerUp);
        window.clearInterval(this.timerInterval);
    }

    // Navigation

    next() {
        // End the talk at the closing slide; the appendix is opened explicitly.
        if (this.index !== this.mainCount - 1) this.goto(this.index + 1);
    }

    toggleAppendix() {
        if (this.mainCount === this.slideTargets.length) return;
        this.goto(this.index < this.mainCount ? this.mainCount : this.mainCount - 1);
    }

    previous() {
        this.goto(this.index - 1);
    }

    goto(index, { updateHash = true, broadcast = true } = {}) {
        const last = this.slideTargets.length - 1;
        this.index = Math.min(Math.max(index, 0), last);

        this.slideTargets.forEach((slide, i) => {
            const active = i === this.index;
            slide.classList.toggle('is-active', active);
            slide.toggleAttribute('inert', !active);
            slide.setAttribute('aria-hidden', String(!active));
        });

        const slide = this.slideTargets[this.index];
        const chapter = slide.dataset.chapter;
        this.chapterTargets.forEach((el) => { el.textContent = slide.dataset.chapterLabel || ''; });
        const inAppendix = this.index >= this.mainCount;
        const counter = inAppendix
            ? `${this.appendixLabelValue} ${this.index - this.mainCount + 1} / ${this.slideTargets.length - this.mainCount}`
            : `${this.index + 1} / ${this.mainCount}`;
        this.counterTargets.forEach((el) => { el.textContent = counter; });
        this.progressTargets.forEach((segment) => {
            segment.classList.toggle('is-current', segment.dataset.chapter === chapter);
            segment.style.setProperty('--fill', this.chapterFill(segment.dataset.chapter));
        });

        if (this.presenterValue) {
            this.renderPresenter();
        }

        if (updateHash) {
            history.replaceState(null, '', `${location.pathname}${location.search}#${this.index + 1}`);
        }
        if (broadcast) {
            this.channel?.postMessage({ type: 'goto', index: this.index });
        }
    }

    key(event) {
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const target = event.target;
        const onControl = target instanceof Element && target.closest('button, a, input, textarea, select');

        switch (event.key) {
            case 'ArrowRight':
            case 'ArrowDown':
            case 'PageDown':
                event.preventDefault();
                this.next();
                break;
            case ' ':
                if (onControl) return;
                event.preventDefault();
                event.shiftKey ? this.previous() : this.next();
                break;
            case 'ArrowLeft':
            case 'ArrowUp':
            case 'PageUp':
                event.preventDefault();
                this.previous();
                break;
            case 'Home':
                event.preventDefault();
                this.goto(0);
                break;
            case 'End':
                event.preventDefault();
                this.goto(this.index < this.mainCount ? this.mainCount - 1 : this.slideTargets.length - 1);
                break;
            case 'a':
            case 'A':
                this.toggleAppendix();
                break;
            case 'Escape':
                if (this.index >= this.mainCount) this.goto(this.mainCount - 1);
                break;
            case 'f':
            case 'F':
                this.toggleFullscreen();
                break;
            case 'p':
            case 'P':
                if (!this.presenterValue) this.openPresenter();
                break;
            default:
                if (/^[1-5]$/.test(event.key) && this.activeLens()) {
                    this.setLens(this.activeLens(), ROLES[Number(event.key) - 1]);
                }
        }
    }

    swipe(event) {
        if (!this.pointerStart || event.pointerType === 'mouse') {
            return;
        }
        const dx = event.clientX - this.pointerStart.x;
        const dy = event.clientY - this.pointerStart.y;
        this.pointerStart = null;
        if (Math.abs(dx) > SWIPE_THRESHOLD && Math.abs(dx) > Math.abs(dy) * 1.5) {
            dx < 0 ? this.next() : this.previous();
        }
    }

    // Role lens (interactive slide)

    selectRole(event) {
        const lens = event.currentTarget.closest('[data-presentation-target="lens"]');
        this.setLens(lens, event.params.role);
    }

    setLens(lens, role, { broadcast = true } = {}) {
        if (!lens || !ROLES.includes(role)) {
            return;
        }
        lens.dataset.lens = role;
        lens.querySelectorAll('[data-roles]').forEach((el) => {
            el.hidden = !el.dataset.roles.split(' ').includes(role);
        });
        lens.querySelectorAll('[data-edit]').forEach((el) => {
            el.classList.toggle('is-editable', el.dataset.edit.split(' ').includes(role));
        });
        this.lensButtonTargets.forEach((button) => {
            if (lens.contains(button)) {
                button.setAttribute('aria-pressed', String(button.dataset.presentationRoleParam === role));
            }
        });
        if (broadcast) {
            this.channel?.postMessage({ type: 'lens', role });
        }
    }

    lensTargetConnected(lens) {
        this.setLens(lens, lens.dataset.lens || ROLES[0], { broadcast: false });
    }

    activeLens() {
        return this.lensTargets.find((lens) => this.slideTargets[this.index]?.contains(lens)) || null;
    }

    // Presenter window

    openPresenter() {
        const url = new URL(location.href);
        url.searchParams.set('view', 'presenter');
        url.hash = String(this.index + 1);
        window.open(url.toString(), 'mds-presenter', 'width=1280,height=800');
    }

    resetTimer() {
        this.startedAt = Date.now();
        this.renderTimer();
    }

    renderPresenter() {
        const current = this.slideTargets[this.index];
        const following = this.index === this.mainCount - 1 ? null : this.slideTargets[this.index + 1];
        const notes = current.querySelector('template[data-notes]');

        this.notesTargets.forEach((el) => {
            el.replaceChildren(notes ? notes.content.cloneNode(true) : document.createTextNode(''));
        });
        this.nextTitleTargets.forEach((el) => {
            el.textContent = following ? following.dataset.title : el.dataset.endLabel;
        });
    }

    renderTimer() {
        const seconds = Math.floor((Date.now() - this.startedAt) / 1000);
        const text = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
        this.timerTargets.forEach((el) => { el.textContent = text; });
    }

    // Window and sync

    receive(message) {
        if (message?.type === 'goto' && Number.isInteger(message.index)) {
            this.goto(message.index, { broadcast: false });
        } else if (message?.type === 'lens') {
            this.lensTargets.forEach((lens) => this.setLens(lens, message.role, { broadcast: false }));
        }
    }

    switchLocale(event) {
        event.preventDefault();
        const url = new URL(event.currentTarget.href);
        url.search = location.search;
        url.hash = String(this.index + 1);
        location.assign(url.toString());
    }

    toggleFullscreen() {
        if (document.fullscreenElement) {
            document.exitFullscreen?.();
        } else {
            document.documentElement.requestFullscreen?.();
        }
    }

    fit() {
        const { clientWidth, clientHeight } = this.viewportTarget;
        const scale = Math.min(clientWidth / STAGE_WIDTH, clientHeight / STAGE_HEIGHT);
        this.stageTarget.style.setProperty('--scale', String(scale > 0 ? scale : 1));
    }

    indexFromHash() {
        const number = parseInt(location.hash.replace('#', ''), 10);
        return Number.isFinite(number) ? number - 1 : 0;
    }

    chapterFill(chapter) {
        const inChapter = this.slideTargets.map((slide, i) => ({ chapter: slide.dataset.chapter, i }))
            .filter((entry) => entry.chapter === chapter);
        if (inChapter.length === 0) return '0%';
        const done = inChapter.filter((entry) => entry.i <= this.index).length;
        return `${(done / inChapter.length) * 100}%`;
    }
}
