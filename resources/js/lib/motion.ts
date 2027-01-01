const QUAD_OUT = 'cubic-bezier(.3333, .6667, .6667, 1)';
const CUBIC_IN = 'cubic-bezier(.3333, 0, .6667, 0)';
const CUBIC_OUT = 'cubic-bezier(.3333, 1, .6667, 1)';
const CUBIC_IN_OUT = 'cubic-bezier(.65, 0, .35, 1)';
const QUART_IN = 'cubic-bezier(.5, 0, .75, 0)';
const QUART_OUT = 'cubic-bezier(.25, 1, .5, 1)';
const QUINT_OUT = 'cubic-bezier(.22, 1, .36, 1)';
const EXPO_OUT = 'cubic-bezier(.16, 1, .3, 1)';

/** Ends with a small bounce past the target. A larger overshoot bounces further. */
function backOut(overshoot: number): string {
    return `cubic-bezier(.3333, ${(overshoot + 3) / 3}, .6667, 1)`;
}

export function prefersReducedMotion(): boolean {
    return typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

interface Motion {
    from?: Keyframe;
    to: Keyframe;
    seconds: number;
    ease: string;
    stagger?: number;
    delay?: number;
}

const running = new WeakMap<Element, Animation>();

function stop(element: Element): void {
    running.get(element)?.cancel();
    running.delete(element);
}

/**
 * Animates elements, each one "stagger" seconds after the one before. With "from", an earlier
 * animation is replaced and the stylesheet applies again at the end. Without it, the element
 * starts from where it is and stays at the end state.
 */
function play(elements: Iterable<Element>, { from, to, seconds, ease, stagger = 0, delay = 0 }: Motion): Animation[] {
    return Array.from(elements, (element, index) => {
        if (from) {
            stop(element);
        }

        const animation = element.animate(from ? [from, to] : [to], {
            duration: seconds * 1000,
            delay: (delay + index * stagger) * 1000,
            easing: ease,
            fill: from ? 'backwards' : 'forwards',
        });
        running.set(element, animation);

        return animation;
    });
}

/** Calls back after the last animation has ended, and never when one of them was replaced. */
function afterAll(animations: Animation[], onDone: () => void): void {
    Promise.all(animations.map((animation) => animation.finished)).then(onDone, () => {});
}

interface PillBox {
    t: number;
    l: number;
    r: number;
    b: number;
}

type PillElement = HTMLElement & { __pillBox?: PillBox };

const quartOut = (progress: number) => 1 - (1 - progress) ** 4;
const quartInOut = (progress: number) => (progress < 0.5 ? 8 * progress ** 4 : 1 - 8 * (1 - progress) ** 4);

/**
 * Signature Fragio sliding clip-path pill with asymmetric caterpillar easing.
 */
export function movePill(
    pill: PillElement | null,
    target: HTMLElement | null,
    { radius = 11, animate = true, lineMode = false }: { radius?: number; animate?: boolean; lineMode?: boolean } = {}
): void {
    if (!pill || !target || !pill.parentElement) return;
    const parent = pill.parentElement;
    const pr = parent.getBoundingClientRect();
    const tr = target.getBoundingClientRect();

    if (pr.width === 0 || pr.height === 0 || tr.width === 0 || tr.height === 0) return;

    const topRel = tr.top - pr.top;
    const leftRel = tr.left - pr.left;
    const rightRel = pr.right - tr.right;
    const bottomRel = pr.bottom - tr.bottom;

    const to: PillBox = lineMode
        ? {
              t: Math.max(0, topRel + tr.height - 2),
              l: Math.max(0, leftRel),
              r: Math.max(0, rightRel),
              b: Math.max(0, bottomRel),
          }
        : {
              t: Math.max(0, topRel),
              l: Math.max(0, leftRel),
              r: Math.max(0, rightRel),
              b: Math.max(0, bottomRel),
          };

    const clip = (e: PillBox) => `inset(${e.t}px ${e.r}px ${e.b}px ${e.l}px round ${radius}px)`;
    const cur = pill.__pillBox || to;
    pill.__pillBox = to;

    pill.style.clipPath = clip(to);
    pill.style.opacity = '1';

    if (!animate || prefersReducedMotion()) return;

    const verticalMove = Math.abs(to.t - cur.t) >= Math.abs(to.l - cur.l);
    const forward = verticalMove ? to.t > cur.t : to.l > cur.l;
    const [start, end, ...sides]: (keyof PillBox)[] = verticalMove ? ['t', 'b', 'l', 'r'] : ['l', 'r', 't', 'b'];
    const lead = forward ? end : start;
    const trail = forward ? start : end;

    // The edges move at different speeds inside one property, so the path is calculated in advance
    const seconds = 0.55;
    const steps = 40;
    const frames = Array.from({ length: steps + 1 }, (_, step): Keyframe => {
        const time = (step / steps) * seconds;
        const edge = (side: keyof PillBox, progress: number) => cur[side] + (to[side] - cur[side]) * progress;
        const box = { ...to };
        box[lead] = edge(lead, quartOut(Math.min(1, time / 0.36)));
        box[trail] = edge(trail, quartInOut(time / seconds));
        for (const side of sides) {
            box[side] = edge(side, quartInOut(Math.min(1, time / 0.45)));
        }

        return { clipPath: clip(box) };
    });
    pill.animate(frames, { duration: seconds * 1000 });
}

export function animateThemeSwitch(btn: HTMLElement | null, applyTheme: () => void): void {
    const icon = btn?.querySelector('svg');
    if (icon && !prefersReducedMotion()) {
        play([icon], { from: { scale: '.7' }, to: { scale: '1' }, seconds: 0.55, ease: backOut(3) });
    }

    const docAny = document as Document & {
        startViewTransition?: (cb: () => void) => { ready: Promise<void> };
    };

    if (!btn || !docAny.startViewTransition || prefersReducedMotion()) {
        applyTheme();
        return;
    }

    const r = btn.getBoundingClientRect();
    const x = r.left + r.width / 2;
    const y = r.top + r.height / 2;
    const radius = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));

    const vt = docAny.startViewTransition(applyTheme);
    vt.ready
        .then(() => {
            document.documentElement.animate(
                { clipPath: [`circle(0px at ${x}px ${y}px)`, `circle(${radius}px at ${x}px ${y}px)`] },
                {
                    duration: 450,
                    easing: 'cubic-bezier(.65,0,.35,1)',
                    pseudoElement: '::view-transition-new(root)',
                }
            );
        })
        .catch(() => {});
}

export function toggleRailWithFlip(
    sideEl: HTMLElement | null,
    mainEl: HTMLElement | null,
    nextRail: boolean,
    onDone?: () => void
): void {
    if (!sideEl || !mainEl || prefersReducedMotion()) {
        document.documentElement.classList.toggle('is-rail', nextRail);
        localStorage.setItem('enova:rail', nextRail ? '1' : '0');
        onDone?.();
        return;
    }

    const icons = Array.from(sideEl.querySelectorAll('.flip-ico'));
    const before = icons.map((icon) => icon.getBoundingClientRect());

    document.documentElement.classList.toggle('is-rail', nextRail);
    localStorage.setItem('enova:rail', nextRail ? '1' : '0');

    const after = icons.map((icon) => icon.getBoundingClientRect());
    const moves = icons.flatMap((icon, index) => {
        const [old, now] = [before[index], after[index]];
        if (old.width === 0 || now.width === 0) return [];

        return play([icon], {
            from: { translate: `${old.left - now.left}px ${old.top - now.top}px` },
            to: { translate: '0 0' },
            seconds: nextRail ? 0.36 : 0.45,
            ease: QUART_OUT,
        });
    });
    afterAll(moves, () => onDone?.());

    if (!nextRail) {
        const labels = sideEl.querySelectorAll('.rail-hide');
        play(labels, {
            from: { opacity: 0, translate: '-8px 0' },
            to: { opacity: 1, translate: '0 0' },
            seconds: 0.4,
            ease: QUART_OUT,
            stagger: 0.01,
            delay: 0.08,
        });
    }
}

export function splitAndAnimateTitle(h1: HTMLElement | null, rawText?: string): void {
    if (!h1) return;
    const text = (rawText ?? h1.dataset.text ?? h1.textContent ?? '').trim();
    if (!text) return;

    if (h1.dataset.split !== text) {
        h1.dataset.text = text;
        h1.dataset.split = text;
        h1.setAttribute('aria-label', text);
        h1.textContent = '';

        const words = text.split(/\s+/);
        words.forEach((word, wi) => {
            const wordSpan = document.createElement('span');
            wordSpan.className = 'word';
            wordSpan.setAttribute('aria-hidden', 'true');

            for (const ch of Array.from(word)) {
                const chSpan = document.createElement('span');
                chSpan.className = 'ch';
                chSpan.textContent = ch;
                wordSpan.appendChild(chSpan);
            }

            h1.appendChild(wordSpan);
            if (wi < words.length - 1) {
                h1.appendChild(document.createTextNode(' '));
            }
        });
    }

    const chars = h1.querySelectorAll<HTMLElement>('.ch');
    if (chars.length === 0) return;

    if (prefersReducedMotion()) {
        chars.forEach(stop);
        return;
    }

    play(chars, {
        from: { translate: '0 115%', rotate: '6deg' },
        to: { translate: '0 0', rotate: '0deg' },
        seconds: 0.85,
        ease: QUINT_OUT,
        stagger: 0.022,
    });
}

let shellIntroPlayed = false;

export function animateShellIntro(
    sideEl: HTMLElement | null,
    topEl: HTMLElement | null,
    pillEl: HTMLElement | null,
    mobEl: HTMLElement | null
): void {
    if (shellIntroPlayed || prefersReducedMotion()) return;
    shellIntroPlayed = true;

    if (sideEl && window.innerWidth > 760) {
        play([sideEl], { from: { translate: '-30px 0' }, to: { translate: '0 0' }, seconds: 0.7, ease: EXPO_OUT });
        const navItems = sideEl.querySelectorAll('.snav__item');
        play(navItems, {
            from: { translate: '-10px 0', opacity: 0 },
            to: { translate: '0 0', opacity: 1 },
            seconds: 0.5,
            ease: QUART_OUT,
            stagger: 0.025,
        });
    }

    if (pillEl) {
        play([pillEl], {
            from: { scale: '.3 1', transformOrigin: 'left center' },
            to: { scale: '1 1', transformOrigin: 'left center' },
            seconds: 0.6,
            ease: backOut(2),
        });
    }

    if (topEl) {
        const topItems = topEl.querySelectorAll('.top__anim');
        play(topItems, {
            from: { translate: '0 -12px', opacity: 0 },
            to: { translate: '0 0', opacity: 1 },
            seconds: 0.6,
            ease: EXPO_OUT,
            stagger: 0.05,
        });
    }

    if (mobEl && window.innerWidth <= 760) {
        play([mobEl], { from: { translate: '0 90px' }, to: { translate: '0 0' }, seconds: 0.6, ease: EXPO_OUT });
    }
}

export function animateCmdOpen(panel: HTMLElement | null, scrim: HTMLElement | null): void {
    if (!panel || prefersReducedMotion()) return;
    if (scrim) {
        play([scrim], { from: { opacity: 0 }, to: { opacity: 1 }, seconds: 0.25, ease: CUBIC_OUT });
    }
    play([panel], {
        from: { translate: '0 -18px', scale: '.97', opacity: 0 },
        to: { translate: '0 0', scale: '1', opacity: 1 },
        seconds: 0.45,
        ease: backOut(1.6),
    });
}

export function animatePageEnter(container: HTMLElement | null, dir = 1): void {
    if (!container || prefersReducedMotion()) return;

    play([container], { from: { translate: `${dir * 26}px 0` }, to: { translate: '0 0' }, seconds: 0.7, ease: EXPO_OUT });
    play(container.querySelectorAll('.kpi, .card, .htile'), {
        from: { opacity: 0, translate: '0 14px', scale: '.985' },
        to: { opacity: 1, translate: '0 0', scale: '1' },
        seconds: 0.65,
        ease: EXPO_OUT,
        stagger: 0.045,
    });
}

export function animateBars(container: HTMLElement | null): void {
    if (!container || prefersReducedMotion()) return;
    play(container.querySelectorAll('.anim-bar'), {
        from: { scale: '1 0', transformOrigin: 'bottom center' },
        to: { scale: '1 1', transformOrigin: 'bottom center' },
        seconds: 0.95,
        ease: EXPO_OUT,
        stagger: 0.04,
        delay: 0.12,
    });
}

export function animateMeters(container: HTMLElement | null): void {
    if (!container || prefersReducedMotion()) return;
    play(container.querySelectorAll('.meter__fill'), {
        from: { scale: '0 1', transformOrigin: 'left center' },
        to: { scale: '1 1', transformOrigin: 'left center' },
        seconds: 1,
        ease: EXPO_OUT,
        stagger: 0.06,
        delay: 0.15,
    });
}

export function animateLineDraw(path: SVGPathElement | null, fillPath?: SVGPathElement | null): void {
    if (!path || prefersReducedMotion()) return;
    const length = path.getTotalLength();
    play([path], {
        from: { strokeDasharray: length, strokeDashoffset: length },
        to: { strokeDasharray: length, strokeDashoffset: 0 },
        seconds: 1.15,
        ease: CUBIC_IN_OUT,
    });

    if (fillPath) {
        play([fillPath], { from: { opacity: 0 }, to: { opacity: 1 }, seconds: 0.6, ease: QUAD_OUT, delay: 0.5 });
    }
}

export function animateDrawerOpen(panel: HTMLElement | null, scrim: HTMLElement | null): void {
    if (!panel || prefersReducedMotion()) return;
    const isMobile = window.innerWidth <= 760;
    if (scrim) {
        play([scrim], { from: { opacity: 0 }, to: { opacity: 1 }, seconds: 0.3, ease: CUBIC_OUT });
    }
    play([panel], {
        from: { translate: isMobile ? '0 100%' : '104% 0' },
        to: { translate: '0 0' },
        seconds: isMobile ? 0.55 : 0.6,
        ease: EXPO_OUT,
    });
    play(panel.querySelectorAll('.drawer-item'), {
        from: { opacity: 0, translate: '0 14px' },
        to: { opacity: 1, translate: '0 0' },
        seconds: 0.5,
        ease: QUART_OUT,
        stagger: 0.04,
        delay: 0.12,
    });
}

export function animateDrawerClose(panel: HTMLElement | null, scrim: HTMLElement | null, onDone: () => void): void {
    if (!panel || prefersReducedMotion()) {
        onDone();
        return;
    }
    const isMobile = window.innerWidth <= 760;
    if (scrim) {
        play([scrim], { to: { opacity: 0 }, seconds: 0.25, ease: CUBIC_IN });
    }
    const closing = play([panel], { to: { translate: isMobile ? '0 100%' : '104% 0' }, seconds: 0.3, ease: QUART_IN });
    afterAll(closing, onDone);
}
