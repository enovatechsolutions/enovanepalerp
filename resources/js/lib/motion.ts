import gsap from 'gsap';
import { Flip } from 'gsap/Flip';

gsap.registerPlugin(Flip);

export function prefersReducedMotion(): boolean {
    return typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

export function Y(duration: number): number {
    return prefersReducedMotion() ? 0 : duration;
}

interface PillBox {
    t: number;
    l: number;
    r: number;
    b: number;
}

type PillElement = HTMLElement & { __pillBox?: PillBox };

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

    if (!animate || prefersReducedMotion()) {
        gsap.set(pill, { clipPath: clip(to), opacity: 1 });
        return;
    }

    const s: PillBox = { ...cur };
    const apply = () => gsap.set(pill, { clipPath: clip(s), opacity: 1 });

    const verticalMove = Math.abs(to.t - cur.t) >= Math.abs(to.l - cur.l);
    if (verticalMove) {
        const down = to.t > cur.t;
        const lead = down ? 'b' : 't';
        const trail = down ? 't' : 'b';
        gsap.killTweensOf(s);
        gsap.to(s, { [lead]: to[lead], duration: Y(0.36), ease: 'power3.out', onUpdate: apply });
        gsap.to(s, { [trail]: to[trail], duration: Y(0.55), ease: 'power3.inOut', onUpdate: apply });
        gsap.to(s, { l: to.l, r: to.r, duration: Y(0.45), ease: 'power3.inOut', onUpdate: apply });
    } else {
        const right = to.l > cur.l;
        const lead = right ? 'r' : 'l';
        const trail = right ? 'l' : 'r';
        gsap.killTweensOf(s);
        gsap.to(s, { [lead]: to[lead], duration: Y(0.36), ease: 'power3.out', onUpdate: apply });
        gsap.to(s, { [trail]: to[trail], duration: Y(0.55), ease: 'power3.inOut', onUpdate: apply });
        gsap.to(s, { t: to.t, b: to.b, duration: Y(0.45), ease: 'power3.inOut', onUpdate: apply });
    }
}

export function animateThemeSwitch(btn: HTMLElement | null, applyTheme: () => void): void {
    const icon = btn?.querySelector('svg');
    if (icon && !prefersReducedMotion()) {
        gsap.fromTo(icon, { scale: 0.7 }, { scale: 1, duration: 0.55, ease: 'back.out(3)', clearProps: 'transform' });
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

    const flipTargets = sideEl.querySelectorAll('.flip-ico');
    const state = Flip.getState(flipTargets);

    document.documentElement.classList.toggle('is-rail', nextRail);
    localStorage.setItem('enova:rail', nextRail ? '1' : '0');

    Flip.from(state, {
        duration: nextRail ? 0.36 : 0.45,
        ease: 'power3.out',
        absolute: false,
        onComplete: () => onDone?.(),
    });

    if (!nextRail) {
        const labels = sideEl.querySelectorAll('.rail-hide');
        gsap.fromTo(
            labels,
            { opacity: 0, x: -8 },
            { opacity: 1, x: 0, duration: 0.4, ease: 'power3.out', stagger: 0.01, delay: 0.08, clearProps: 'transform,opacity' }
        );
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

    gsap.killTweensOf(chars);
    if (prefersReducedMotion()) {
        gsap.set(chars, { clearProps: 'transform' });
        return;
    }

    gsap.fromTo(
        chars,
        { yPercent: 115, rotation: 6 },
        {
            yPercent: 0,
            rotation: 0,
            duration: Y(0.85),
            ease: 'power4.out',
            stagger: Y(0.022),
            clearProps: 'transform',
        }
    );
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
        gsap.fromTo(sideEl, { x: -30 }, { x: 0, duration: Y(0.7), ease: 'expo.out', clearProps: 'transform' });
        const navItems = sideEl.querySelectorAll('.snav__item');
        if (navItems.length > 0) {
            gsap.fromTo(
                navItems,
                { x: -10, opacity: 0 },
                { x: 0, opacity: 1, duration: Y(0.5), ease: 'power3.out', stagger: Y(0.025), clearProps: 'transform,opacity' }
            );
        }
    }

    if (pillEl) {
        gsap.fromTo(
            pillEl,
            { scaleX: 0.3, transformOrigin: 'left center' },
            { scaleX: 1, duration: Y(0.6), ease: 'back.out(2)', clearProps: 'transform' }
        );
    }

    if (topEl) {
        const topItems = topEl.querySelectorAll('.top__anim');
        if (topItems.length > 0) {
            gsap.fromTo(
                topItems,
                { y: -12, opacity: 0 },
                { y: 0, opacity: 1, duration: Y(0.6), ease: 'expo.out', stagger: Y(0.05), clearProps: 'transform,opacity' }
            );
        }
    }

    if (mobEl && window.innerWidth <= 760) {
        gsap.fromTo(mobEl, { y: 90 }, { y: 0, duration: Y(0.6), ease: 'expo.out', clearProps: 'transform' });
    }
}

export function animateCmdOpen(panel: HTMLElement | null, scrim: HTMLElement | null): void {
    if (!panel || prefersReducedMotion()) return;
    if (scrim) {
        gsap.fromTo(scrim, { opacity: 0 }, { opacity: 1, duration: Y(0.25), ease: 'power2.out' });
    }
    gsap.fromTo(
        panel,
        { y: -18, scale: 0.97, opacity: 0 },
        { y: 0, scale: 1, opacity: 1, duration: Y(0.45), ease: 'back.out(1.6)', clearProps: 'transform,opacity' }
    );
}

export function animatePageEnter(container: HTMLElement | null, dir = 1): void {
    if (!container || prefersReducedMotion()) return;

    gsap.killTweensOf(container);
    gsap.fromTo(
        container,
        { x: dir * 26 },
        { x: 0, duration: Y(0.7), ease: 'expo.out', clearProps: 'transform' }
    );

    const blocks = container.querySelectorAll('.kpi, .card, .htile');
    if (blocks.length > 0) {
        gsap.killTweensOf(blocks);
        gsap.fromTo(
            blocks,
            { opacity: 0, y: 14, scale: 0.985 },
            {
                opacity: 1,
                y: 0,
                scale: 1,
                duration: Y(0.65),
                ease: 'expo.out',
                stagger: Y(0.045),
                clearProps: 'transform,opacity',
            }
        );
    }
}

export function animateBars(container: HTMLElement | null): void {
    if (!container || prefersReducedMotion()) return;
    const bars = container.querySelectorAll('.anim-bar');
    if (bars.length === 0) return;

    gsap.fromTo(
        bars,
        { scaleY: 0, transformOrigin: 'bottom center' },
        {
            scaleY: 1,
            duration: 0.95,
            ease: 'expo.out',
            stagger: 0.04,
            delay: 0.12,
            clearProps: 'transform',
        }
    );
}

export function animateMeters(container: HTMLElement | null): void {
    if (!container || prefersReducedMotion()) return;
    const fills = container.querySelectorAll('.meter__fill');
    if (fills.length === 0) return;

    gsap.fromTo(
        fills,
        { scaleX: 0, transformOrigin: 'left center' },
        {
            scaleX: 1,
            duration: 1.0,
            ease: 'expo.out',
            stagger: 0.06,
            delay: 0.15,
            clearProps: 'transform',
        }
    );
}

export function animateLineDraw(path: SVGPathElement | null, fillPath?: SVGPathElement | null): void {
    if (!path || prefersReducedMotion()) return;
    const length = path.getTotalLength();
    gsap.set(path, { strokeDasharray: length, strokeDashoffset: length });
    gsap.to(path, { strokeDashoffset: 0, duration: 1.15, ease: 'power2.inOut', clearProps: 'strokeDasharray,strokeDashoffset' });

    if (fillPath) {
        gsap.fromTo(fillPath, { opacity: 0 }, { opacity: 1, duration: 0.6, delay: 0.5, clearProps: 'opacity' });
    }
}

export function animateDrawerOpen(panel: HTMLElement | null, scrim: HTMLElement | null): void {
    if (!panel || prefersReducedMotion()) return;
    const isMobile = window.innerWidth <= 760;
    if (scrim) {
        gsap.fromTo(scrim, { opacity: 0 }, { opacity: 1, duration: 0.3, ease: 'power2.out' });
    }
    gsap.fromTo(
        panel,
        isMobile ? { yPercent: 100 } : { xPercent: 104 },
        isMobile ? { yPercent: 0, duration: 0.55, ease: 'expo.out' } : { xPercent: 0, duration: 0.6, ease: 'expo.out' }
    );
    const bodyItems = panel.querySelectorAll('.drawer-item');
    if (bodyItems.length > 0) {
        gsap.fromTo(
            bodyItems,
            { opacity: 0, y: 14 },
            { opacity: 1, y: 0, duration: 0.5, ease: 'power3.out', stagger: 0.04, delay: 0.12, clearProps: 'transform,opacity' }
        );
    }
}

export function animateDrawerClose(panel: HTMLElement | null, scrim: HTMLElement | null, onDone: () => void): void {
    if (!panel || prefersReducedMotion()) {
        onDone();
        return;
    }
    const isMobile = window.innerWidth <= 760;
    if (scrim) {
        gsap.to(scrim, { opacity: 0, duration: 0.25, ease: 'power2.in' });
    }
    gsap.to(panel, {
        ...(isMobile ? { yPercent: 100 } : { xPercent: 104 }),
        duration: 0.3,
        ease: 'power3.in',
        onComplete: onDone,
    });
}
