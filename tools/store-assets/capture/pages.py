"""Which page of the app is behind each capture, and the script that scrolls it and hides what a store picture must not show.

The players stand in people.json beside this file, which git ignores: the repository is public, and who agreed to be in the
pictures is kept outside it (docs/features/mobile-apps/store/storyboard.md "Rules for every picture"). Everybody visible has
agreed; the people on `activity` are made up (sandbox).
"""
import json
import sys
from dataclasses import dataclass
from pathlib import Path

LOCALES = ("en", "cs", "de", "es", "fr", "ja")

PEOPLE = Path(__file__).with_name("people.json")
ROLES = ("hero", "year", "compared_with")


def person(role: str) -> str:
    """The production player's id: `hero` is the account the app is signed in as, `year` is also the comparison's left side"""
    people = json.loads(PEOPLE.read_text()) if PEOPLE.exists() else {}
    if not people.get(role):
        sys.exit(f"{PEOPLE} has no player for '{role}': the file is not in the repository, ask Jan (keys: {', '.join(ROLES)})")
    return people[role]


# Production
BOARD_PUZZLE = "01969c77-ba7a-7094-b215-469082f25319"  # solved by the hero: the chart says "You"
PREDICTION_PUZZLE = "019b9072-a8ff-79ee-a16e-e8431411575a"  # not solved by the hero, many solvers
PICKER_SEED = "9b4ac941"  # which puzzle of the shelf the picker shows
YEAR = 2026
EVENT = "Puzzlemeisterschaft 2027"  # the first event on `10-community`; past events leave the list: choose another then
LENT_TO = ("Grandma", "Puzzle club", "Tom", "Anna")  # the hero's made-up borrowers, translated below

# Sandbox, `activity`: how many seconds ago each of the chosen results looks saved. The page lists only the newest hundred,
# so results cannot be named by id: the script takes the first ones with a picture, a new player and a new puzzle
ACTIVITY_AGES = (8, 15, 25, 39, 53, 74, 131)


def six(en, cs, de, es, fr, ja) -> dict[str, str]:
    return dict(en=en, cs=cs, de=de, es=es, fr=fr, ja=ja)


BORROWERS = six(LENT_TO, ("Babičce", "Puzzle klubu", "Tomovi", "Anně"), ("Oma", "Puzzleclub", "Tom", "Anna"),
                ("Abuela", "Club de puzzles", "Tom", "Anna"), ("Mamie", "Club de puzzle", "Tom", "Anna"),
                ("おばあちゃん", "パズルクラブ", "トムさん", "アンナさん"))
PUZZLE = six("/en/puzzle/", "/puzzle/", "/de/puzzle/", "/es/puzzle/", "/fr/puzzle/", "/ja/パズル/")
STATISTICS = six("/en/player-statistics/", "/statistiky-hrace/", "/de/spieler-statistiken/", "/es/estadisticas-jugador/",
                 "/fr/statistiques-joueur/", "/ja/プレイヤー統計/")
LENT = six("/en/lend-borrow-list/", "/vypujcky/", "/de/leih-liste/", "/es/lista-prestamos/", "/fr/liste-prets/",
           "/ja/貸し借りリスト/")
PICKER = six("/en/what-to-solve-next", "/co-skladat-dal", "/de/welches-puzzle-als-naechstes", "/es/que-puzzle-armar",
             "/fr/quel-puzzle-faire", "/ja/次のパズル")
EVENTS = six("/en/events", "/eventy", "/de/veranstaltungen", "/es/eventos", "/fr/evenements", "/ja/イベント")
RECENT = six("/en/recent-activity", "/nedavna-aktivita", "/de/aktuelle-aktivitaet", "/es/actividad-reciente",
             "/fr/activite-recente", "/ja/最近のアクティビティ")

# The temporary "New" badges, the bar of an event running today, what only an admin sees, shop offers and prices
CLEAN = r"""document.querySelectorAll('[data-controller~=live-event-pill]').forEach(function(e){e.style.display='none'});
document.querySelectorAll('.badge').forEach(function(e){if(/^(New|Nové|Novinka|Nový|Neu|Nuevo|Novedad|Nouveau|Nouveauté|新着|新機能|新しい|新)$/i.test(e.textContent.trim()))e.style.display='none'});
document.querySelectorAll('a').forEach(function(e){var t=e.textContent.replace(/\s+/g,' ').trim();if(/offers? from/.test(t)&&t.length<40||/[$€£¥]|\bKč\b/.test(t)&&t.length<60)e.style.setProperty('display','none','important');if(e.querySelector('.bi-clock-history')&&e.classList.contains('btn')&&e.previousElementSibling)e.parentElement.style.setProperty('display','none','important')});
"""
# The page's own bar with the player or the puzzle, as after scrolling
BAR = r"""var bar=document.querySelector('.compact-bar');if(bar)['transition:none','transform:none','visibility:visible','opacity:1'].forEach(function(x){var k=x.split(':');bar.style.setProperty(k[0],k[1],'important')});
"""
# "All 440": the first filter of the statistics
ALL_RESULTS = r"""var m=[].slice.call(document.querySelectorAll('a,button,label')).filter(function(e){return !/Karma/.test(e.textContent)&&/^\D+\s\d{3,4}$/.test(e.textContent.trim())&&e.getBoundingClientRect().height>0})[0];
"""
# Only people who agreed may be seen: the first AGREED rows of BOARD_PUZZLE's leaderboard, none of PREDICTION_PUZZLE's. The rows
# keep their height, so the page does not move
AGREED = 5


def only_rows(count: int) -> str:
    return (f"document.querySelectorAll('#puzzle-times tr.lb-row').forEach(function(r,i){{if(i>={count})r.style.visibility='hidden'}});")


# The chart of everybody's times is a member's; the page has a hidden canvas too
CHART = "[].slice.call(document.querySelectorAll('canvas')).filter(function(c){return c.getBoundingClientRect().height>0})[0]"
# Runs before every script: its errors, also late ones, are ours - they must not reach the page's error beacon
# (base.html.twig data-native-js-error-beacon), which would report them to Sentry as an error of the apps
QUIET = r"""['error','unhandledrejection'].forEach(function(n){window.addEventListener(n,function(e){e.stopImmediatePropagation();console.log('store shot: '+(e.message||e.reason))},true)});
"""
# A page too short to scroll its frame to the top gets room below
ROOM = "document.body.style.paddingBottom='900px';"
# The account remembers Solo / Pair / Team for every puzzle page: the picture needs Solo, whose card has the zones
PREDICTED = ROOM + r"""var e=document.querySelector('.est-card');
if(!e||!e.querySelector('[data-testid=estimate-card-zones]'))throw new Error('no prediction: signed in as a member, and Solo chosen on the puzzle page?');"""


# The height of the player's header, which stays at the top while the page scrolls
HEADER = "(function(){var h=document.querySelector('.player-slim');return h?h.offsetHeight:88})()"


def scroll_to(element: str, below_top: int | str) -> str:
    return (f"var c={element};window.scrollTo({{top:c.getBoundingClientRect().top+scrollY-({below_top}),behavior:'instant'}});"
            "window.dispatchEvent(new Event('scroll'));")


def hide_above(element: str) -> str:
    """iOS: the glass bar lets the page behind it shine through - nothing may lie there."""
    return (f"var k={element},y=k.getBoundingClientRect().top+scrollY;document.querySelectorAll('body *').forEach(function(e){{"
            "if(e.contains(k)||k.contains(e))return;var r=e.getBoundingClientRect();"
            "if(r.height>0&&r.bottom+scrollY<=y+1&&!e.closest('nav,header'))e.style.visibility='hidden'});")


# The first three rows of the leaderboard, for the leaderboard tile of slide 3 (board.json). A magenta frame around each face
# tells capture.py where to cut it out of the screenshot; the flag in its corner goes
ROWS = "[].slice.call(document.querySelectorAll('#puzzle-times tr.lb-row')).slice(0,3)"
FACES = r"""document.querySelectorAll('.lb-flag').forEach(function(e){e.style.display='none'});
""" + ROWS + r""".forEach(function(r){var f=r.querySelector('.lb-avatar-img');if(f.tagName==='IMG')f.loading='eager';var b=f.getBoundingClientRect(),d=document.createElement('div');
d.style.cssText='position:absolute;box-sizing:content-box;border:2px solid #f0f;z-index:9;left:'+(b.left+scrollX-2)+'px;top:'+(b.top+scrollY-2)+'px;width:'+b.width+'px;height:'+b.height+'px';document.body.appendChild(d)});
"""
FACES_PROBE = ("JSON.stringify(" + ROWS + ".map(function(r){return [r.querySelector('.lb-name').textContent.trim(),"
               "r.querySelector('.times-time').textContent.trim()]}))")
WHERE = "window.__found===undefined?location.pathname:window.__found+' results'"


@dataclass(frozen=True)
class Page:
    path: str
    script: str
    tab: int = 0  # iOS: which tab is lit
    app: str = "production"
    ready: str = "performance.now()>8000"  # iOS: when the page is complete
    wait: int = 6500  # Android: the same in milliseconds
    settle: float = 2.2  # Android: seconds between the script and the picture
    probe: str = WHERE
    own_picture: bool = False  # Android: the emulator's WebView runs out of tile memory on this page


def lent(platform: str, code: str) -> str:
    names = json.dumps([LENT_TO, BORROWERS[code]], ensure_ascii=False)
    words = (ROOM + "document.querySelectorAll('.collection-select-check').forEach(function(e){e.style.display='none'});"
             f"var names={names};var w=document.createTreeWalker(document.querySelector('#lent-list-container'),4),n;"
             "while(n=w.nextNode())names[0].forEach(function(v,i){n.data=n.data.replace(v,names[1][i])});")
    # Everything between the player's header and the Lent out / Borrowed switch goes
    # Taken away whole, the heading never goes under the bar: no name there. In German and Spanish the iPhone's bar cuts it
    hide = "visibility='hidden'" if platform == "ios" and code not in ("de", "es") else "display='none'"
    above = ("var t=document.querySelector('#lent-tab').parentElement,p=t.previousElementSibling;"
             "while(p&&!p.querySelector('.player-head-name,.compact-bar-name')){p.style." + hide + ";p=p.previousElementSibling}")
    if platform == "ios":
        return words + above + f"t.style.marginTop='{200 if 'visibility' in hide else 420}px';" + scroll_to("t", HEADER + "+12")
    return words + above + BAR + scroll_to("t", HEADER + "+12")


def activity() -> str:
    """A few results as if they had just been saved; the banner of the sandbox goes."""
    return (CLEAN + f"var ages={json.dumps(ACTIVITY_AGES)};" + r"""
var b=[].slice.call(document.querySelectorAll('a')).filter(function(a){return /^https:\/\/myspeedpuzzling\.com\/?/.test(a.getAttribute('href')||'')})[0];
if(b){var p=b;while(p.parentElement&&p.parentElement.textContent.trim().length<260&&p.parentElement!==document.body)p=p.parentElement;p.style.display='none'}
var rs=[].slice.call(document.querySelectorAll('tr[id^=activity-]')),now=Date.now(),seen={};window.__found=0;
rs.forEach(function(r){var who=r.querySelector('.ps-members').textContent.trim(),what=r.querySelector('.ps-puzzle-name').textContent.trim();
if(window.__found===ages.length||seen[who]||seen[what]||!r.querySelector('img')){r.style.display='none';return}
seen[who]=seen[what]=1;r.querySelectorAll('img').forEach(function(m){m.loading='eager'});
r.querySelectorAll('time').forEach(function(t){t.setAttribute('datetime',new Date(now-ages[window.__found]*1000).toISOString());t.setAttribute('data-relative-time','')});window.__found++});document.querySelectorAll('.ps-members .rank-icon').forEach(function(e){e.style.display='none'});
var c=document.querySelector('[data-relative-time-server-now-value]');c.setAttribute('data-relative-time-server-now-value',Math.floor(now/1000)-1);window.scrollTo(0,0);
""")


def ios(name: str, code: str) -> Page:
    compare = f"/{code}/compare?kind=solo&tab=charts&with=p-{person('year')},p-{person('compared_with')}"
    head, chart = "document.querySelector('.cmp-card')", "document.querySelectorAll('canvas')[1].closest('.card')"
    return {
        "year": lambda: Page(f"{STATISTICS[code]}{person('year')}?year={YEAR}",
                             CLEAN + ALL_RESULTS + hide_above("m") + scroll_to("m", 6), tab=4),
        "board": lambda: Page(PUZZLE[code] + BOARD_PUZZLE, CLEAN + only_rows(AGREED) + scroll_to(CHART, 190), tab=1),
        "board-rows": lambda: Page(PUZZLE[code] + BOARD_PUZZLE, CLEAN + FACES + scroll_to("document.querySelector('#puzzle-times')", 200),
                                   tab=1, probe=FACES_PROBE),
        "cmp-d": lambda: Page(compare, CLEAN + hide_above(head) + scroll_to(head, 12), tab=3),
        "cmp-f": lambda: Page(compare, CLEAN + hide_above(chart) + scroll_to(chart, 12), tab=3),
        "lent": lambda: Page(LENT[code] + person("hero"), CLEAN + lent("ios", code), tab=4),
        "prediction": lambda: Page(PUZZLE[code] + PREDICTION_PUZZLE,
                                   CLEAN + only_rows(0) + PREDICTED + scroll_to("e", 90) + "setTimeout(function(){" + BAR + "},700);", tab=1),
        "picker": lambda: Page(f"{PICKER[code]}?source=mine&solved=never&seed={PICKER_SEED}", CLEAN + "window.scrollTo(0,0);",
                               tab=4, ready="performance.now()>6000"),
        "10-community": lambda: Page(EVENTS[code], CLEAN + scroll_to(
            f"[].slice.call(document.querySelectorAll('li.ev-row')).find(function(e){{return e.textContent.indexOf('{EVENT}')>=0}})", 34), tab=3),
        "progress": lambda: Page(f"/{code}/insights", CLEAN + scroll_to("document.querySelector('#insights-improvement .ins-take')", HEADER + "+12"),
                                 tab=4, ready=r"""(function(){var s=document.querySelector('#insights-improvement');if(s&&s.querySelector('canvas')&&performance.now()>9000)return true;
var f=[].slice.call(document.querySelectorAll('turbo-frame')).find(function(e){return /improvement/.test(e.id+e.getAttribute('src'))});if(f)f.scrollIntoView();return false})()"""),
        "activity": lambda: Page(RECENT[code], activity(), tab=3, app="sandbox",
                                 ready="performance.now()>6000&&document.querySelector('tr[id^=activity-] time')"),
    }[name]()


def android(name: str, code: str) -> Page:
    return {
        "year": lambda: Page(f"{STATISTICS[code]}{person('year')}?year={YEAR}", CLEAN + ALL_RESULTS + BAR + scroll_to("m", HEADER + "+12"), settle=4),
        "board": lambda: Page(PUZZLE[code] + BOARD_PUZZLE, CLEAN + only_rows(AGREED) + scroll_to(CHART, 78)),
        "lent": lambda: Page(LENT[code] + person("hero"), CLEAN + lent("android", code)),
        "prediction": lambda: Page(PUZZLE[code] + PREDICTION_PUZZLE, CLEAN + only_rows(0) + PREDICTED + BAR + scroll_to("e", 90), settle=3),
        "picker": lambda: Page(f"{PICKER[code]}?source=mine&solved=never&seed={PICKER_SEED}", CLEAN + "window.scrollTo(0,0);"),
        # Only the chosen event and what follows it: a jump far down leaves the emulator's WebView half drawn
        "10-community": lambda: Page(EVENTS[code], CLEAN + f"var name='{EVENT}',year='{YEAR + 1}';" + r"""
var t=[].slice.call(document.querySelectorAll('li.ev-row')).filter(function(e){return e.textContent.indexOf(name)>=0})[0];
var n=t;while(n&&n!==document.body){var p=n.previousElementSibling;while(p){if(!p.contains(document.querySelector('[id^=native-nav-badge-]'))&&!(n===t&&!p.matches('li.ev-row'))&&p.textContent.slice(0,40).indexOf(year)<0)p.style.display='none';p=p.previousElementSibling}n=n.parentElement}
window.scrollTo({top:0,behavior:'instant'});return new Promise(function(d){setTimeout(function(){window.scrollTo({top:t.getBoundingClientRect().top+scrollY-ROOM_ABOVE,behavior:'instant'});d(1)},1500)});""".replace("ROOM_ABOVE", "39" if code == "ja" else "44"),
                                     settle=4, own_picture=True),
        "progress": lambda: Page(f"/{code}/insights", CLEAN + r"""return new Promise(function(done){var f=[].slice.call(document.querySelectorAll('turbo-frame')).filter(function(e){return /improvement/.test(e.id+e.getAttribute('src'))})[0];if(f)f.scrollIntoView();
setTimeout(function(){""" + CLEAN + scroll_to("document.querySelector('#insights-improvement .ins-take')||document.querySelector('#insights-improvement')", HEADER + "+12")
                                 + "done(!!document.querySelector('#insights-improvement canvas'))},6000)});"),
        "activity": lambda: Page(RECENT[code], activity(), app="sandbox", settle=4),
    }[name]()


NAMES = {
    "ios": ("year", "board", "cmp-d", "cmp-f", "lent", "prediction", "picker", "10-community", "progress", "activity"),
    "ipad": ("lent", "prediction", "picker", "10-community", "progress"),  # slides.py IPAD_SLIDES
    "android": ("year", "board", "lent", "prediction", "picker", "10-community", "progress", "activity"),
}
