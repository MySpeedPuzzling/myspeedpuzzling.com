// A readout of what the browser reports about the screen's bottom (phase 1b "Inner scroller", Jan 2026-12-09): iOS 26
// Safari has three tab layouts (Compact pill, Bottom, Top) and each says different things - Jan screenshots this in
// each. Web only, loaded by app.js only after `?navdebug=1` (kept for the tab in sessionStorage, `?navdebug=0` ends
// it). REMOVE together with the "hide" mode switch once the phone web's bars are settled.

const KEY = 'msp-navdebug';

export function navDebugWanted() {
    try {
        const match = /[?&]navdebug=([01])(&|$)/.exec(window.location.search);

        if (match) {
            if (match[1] === '1') {
                window.sessionStorage.setItem(KEY, '1');
            } else {
                window.sessionStorage.removeItem(KEY);
            }
        }

        return window.sessionStorage.getItem(KEY) === '1';
    } catch {
        return false;
    }
}

function probe(style) {
    const element = document.createElement('div');
    element.setAttribute('aria-hidden', 'true');
    element.style.cssText = `position:fixed;top:0;left:0;width:0;visibility:hidden;pointer-events:none;${style}`;
    document.documentElement.appendChild(element);

    return element;
}

export function startNavDebug() {
    const box = document.createElement('pre');
    box.setAttribute('aria-hidden', 'true');
    box.style.cssText = 'position:fixed;top:35%;left:6px;z-index:2147483647;margin:0;padding:6px 8px;max-width:calc(100vw - 12px);'
        + 'background:rgba(0,0,0,.78);color:#fff;font:11px/1.35 ui-monospace,Menlo,monospace;border-radius:6px;pointer-events:none;white-space:pre';
    document.documentElement.appendChild(box);

    const probes = {
        safeBottom: probe('height:0;padding-bottom:env(safe-area-inset-bottom,0px)'),
        safeTop: probe('height:0;padding-top:env(safe-area-inset-top,0px)'),
        dvh: probe('height:100dvh'),
        svh: probe('height:100svh'),
        lvh: probe('height:100lvh'),
        vh: probe('height:100vh'),
        bar: probe('height:var(--tab-bar-height,0px)'),
    };
    const px = (element) => Math.round(element.getBoundingClientRect().height * 10) / 10;

    let frame = null;
    const draw = () => {
        frame = null;
        const viewport = window.visualViewport;
        const scroller = document.getElementById('page-scroller');
        const bar = document.querySelector('.web-tab-bar');
        const barBox = bar ? bar.getBoundingClientRect() : null;
        const root = document.documentElement;

        box.textContent = [
            `innerH ${window.innerHeight}  outerH ${window.outerHeight}  screenH ${window.screen.height}`,
            `vv.h ${viewport ? Math.round(viewport.height * 10) / 10 : '-'}  vv.top ${viewport ? Math.round(viewport.offsetTop * 10) / 10 : '-'}  scale ${viewport ? viewport.scale : '-'}`,
            `safe-bottom ${probes.safeBottom.offsetHeight}  safe-top ${probes.safeTop.offsetHeight}`,
            `100dvh ${px(probes.dvh)}  svh ${px(probes.svh)}  lvh ${px(probes.lvh)}  vh ${px(probes.vh)}`,
            `html.clientH ${root.clientHeight}  doc.scrollH ${root.scrollHeight}  winY ${Math.round(window.scrollY)}`,
            `body.h ${Math.round(document.body.getBoundingClientRect().height)}  scroller ${scroller ? `${Math.round(scroller.scrollTop)}/${scroller.scrollHeight - scroller.clientHeight}` : '-'}`,
            `gap ${root.style.getPropertyValue('--viewport-bottom-gap') || '-'}  --tab-bar-height ${px(probes.bar)}`,
            `bar ${barBox ? `${Math.round(barBox.top)}-${Math.round(barBox.bottom)}` : '-'}  mode ${(root.className.match(/navmode-\w+/) || ['always'])[0]}`,
            `standalone ${window.matchMedia('(display-mode: standalone)').matches}`,
        ].join('\n');
    };
    const later = () => {
        if (frame === null) {
            frame = requestAnimationFrame(draw);
        }
    };

    window.addEventListener('resize', later, { passive: true });
    window.visualViewport?.addEventListener('resize', later, { passive: true });
    window.visualViewport?.addEventListener('scroll', later, { passive: true });
    window.addEventListener('scroll', later, { passive: true, capture: true });
    document.addEventListener('turbo:load', later);
    draw();
    setTimeout(draw, 500);
}
