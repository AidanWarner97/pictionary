#!/usr/bin/env python3
"""Exercise the host and TV display with ChromeDriver and no Python dependencies."""

import json
import os
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

url = os.environ.get("PICTIONARY_TEST_BASE_URL")
driver = os.environ.get("CHROMEDRIVER")
browser = os.environ.get("CHROME_BINARY")
if not url or not driver or not browser:
    raise SystemExit("Set PICTIONARY_TEST_BASE_URL, CHROMEDRIVER and CHROME_BINARY.")

with socket.socket() as sock:
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
endpoint = f"http://127.0.0.1:{port}"


def request(method, path, data=None):
    payload = None if data is None else json.dumps(data).encode()
    req = urllib.request.Request(
        endpoint + path,
        data=payload,
        method=method,
        headers={"Content-Type": "application/json"},
    )
    try:
        with urllib.request.urlopen(req, timeout=15) as response:
            return json.load(response)["value"]
    except urllib.error.HTTPError as error:
        raise RuntimeError(error.read().decode()) from error


def wait(predicate, message):
    for _ in range(100):
        if predicate():
            return
        time.sleep(0.1)
    raise RuntimeError(message)


def driver_ready():
    try:
        return request("GET", "/status")["ready"]
    except (OSError, urllib.error.URLError):
        return False


with tempfile.TemporaryDirectory(prefix="pictionary-browser-") as profile:
    process = subprocess.Popen(
        [driver, f"--port={port}"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL
    )
    session = None
    try:
        wait(lambda: process.poll() is not None or driver_ready(), "Driver did not start")
        if process.poll() is not None:
            raise RuntimeError("Driver exited unexpectedly")
        session = request(
            "POST",
            "/session",
            {"capabilities": {"alwaysMatch": {
                "browserName": "chrome",
                "goog:chromeOptions": {
                    "binary": browser,
                    "args": ["--headless", "--disable-gpu", "--window-size=1280,900",
                             f"--user-data-dir={profile}"],
                },
            }}},
        )["sessionId"]
        prefix = f"/session/{session}"

        def execute(script, *args):
            return request("POST", prefix + "/execute/sync", {"script": script, "args": args})

        def navigate(address):
            request("POST", prefix + "/url", {"url": address})

        def select_window(handle):
            request("POST", prefix + "/window", {"handle": handle})

        def check_icons():
            execute("""
                const icons = Array.from(document.querySelectorAll('.icon'));
                if (!icons.length) throw new Error('No imported icons found');
                return Promise.all(icons.map(async icon => {
                    if (!icon.closest('[aria-hidden="true"]')) {
                        throw new Error('Decorative icon is exposed to screen readers');
                    }
                    const mask = getComputedStyle(icon).maskImage;
                    if (!mask.startsWith('url(')) throw new Error('Icon has no SVG mask');
                    const source = new URL(mask.slice(4, -1).replaceAll('"', ''), location.href);
                    if (source.origin !== location.origin || !source.pathname.includes('/icons/')) {
                        throw new Error('Icon does not use a local imported asset');
                    }
                    const image = new Image();
                    image.src = source.href;
                    await image.decode();
                    const canvas = document.createElement('canvas');
                    canvas.width = canvas.height = 24;
                    const context = canvas.getContext('2d');
                    context.drawImage(image, 0, 0, 24, 24);
                    if (!context.getImageData(0, 0, 24, 24).data.some(
                        (value, index) => index % 4 === 3 && value > 0)) {
                        throw new Error('Imported SVG is blank');
                    }
                }));
            """)

        def check_fireworks():
            positions = execute("""
                return Array.from(document.querySelectorAll('#fireworks span'), burst => {
                    const animation = burst.getAnimations()[0];
                    animation.pause();
                    animation.currentTime = 0;
                    if (getComputedStyle(burst).opacity !== '0') {
                        throw new Error('Firework is visible before its delayed animation');
                    }
                    const {delay, duration} = animation.effect.getTiming();
                    animation.currentTime = delay + duration * 0.25;
                    if (getComputedStyle(burst).opacity !== '1') {
                        throw new Error('Firework never becomes visible');
                    }
                    animation.currentTime = delay + duration * 0.75;
                    if (getComputedStyle(burst).opacity !== '0') {
                        throw new Error('Firework remains visible after bursting');
                    }
                    animation.currentTime = 0;
                    const left = parseFloat(burst.style.left);
                    const top = parseFloat(burst.style.top);
                    if (!(left >= 12 && left <= 88 && top >= 15 && top <= 85)) {
                        throw new Error('Firework position was not initialized');
                    }
                    return [burst.style.left, burst.style.top];
                });
            """)
            execute("""
                const code = document.querySelector('#room-label').textContent.replace('Room ', '');
                return request('state', {code}).then(snapshot => heading(snapshot));
            """)
            assert execute("""
                return Array.from(document.querySelectorAll('#fireworks span'), burst =>
                    [burst.style.left, burst.style.top]);
            """) == positions, "Polling must not reset firework positions"
            execute("""
                window.fireworkIteration = null;
                const burst = document.querySelector('#fireworks span');
                burst.addEventListener('animationiteration', () => {
                    window.fireworkIteration = {
                        position: [burst.style.left, burst.style.top],
                        opacity: getComputedStyle(burst).opacity
                    };
                }, {once: true});
                const animation = burst.getAnimations()[0];
                const {delay, duration} = animation.effect.getTiming();
                animation.currentTime = delay + duration - 25;
                animation.play();
            """)
            wait(lambda: execute("return !!window.fireworkIteration"),
                 "Firework did not repeat its animation")
            iteration = execute("return window.fireworkIteration")
            assert iteration["position"] != positions[0], "Firework repeated at the same position"
            assert iteration["opacity"] == "0", "Firework moved while visible"
            execute("""
                document.querySelectorAll('#fireworks span').forEach(burst =>
                    burst.getAnimations()[0].play());
            """)

        navigate(url)
        check_icons()
        for width, height in [(1280, 900), (1024, 768), (600, 900), (360, 640)]:
            request("POST", prefix + "/window/rect", {"width": width, "height": height})
            wait(lambda: execute("return innerWidth") == width, "Welcome viewport did not resize")
            widths = execute("""
                return {
                    header: document.querySelector('.topbar').getBoundingClientRect().width,
                    cards: document.querySelector('.cards').getBoundingClientRect().width
                };
            """)
            assert abs(widths["header"] - widths["cards"]) < 1, widths
        request("POST", prefix + "/window/rect", {"width": 1280, "height": 900})
        execute("""
            document.querySelector('#create-form [name=name]').value = 'Host';
            document.querySelector('#mode').value = 'manual';
            document.querySelector('#create-form').requestSubmit();
        """)
        wait(lambda: execute("return !document.querySelector('#game').hidden"), "Room was not created")
        check_icons()
        room = execute("return document.querySelector('#room-code').textContent")
        for width, height in [(1024, 768), (360, 640), (320, 640)]:
            request("POST", prefix + "/window/rect", {"width": width, "height": height})
            wait(lambda: execute("return innerWidth") == width, "Lobby viewport did not resize")
            layout = execute("""
                const heading = document.querySelector('.lobby-heading').getBoundingClientRect();
                const title = document.querySelector('.lobby-heading h2').getBoundingClientRect();
                const button = document.querySelector('#share-room').getBoundingClientRect();
                return {heading: heading.toJSON(), title: title.toJSON(), button: button.toJSON(),
                    label: document.querySelector('#share-room').getAttribute('aria-label')};
            """)
            assert layout["label"] == "Share room"
            assert layout["button"]["width"] >= 44 and layout["button"]["height"] >= 44, layout
            assert layout["title"]["right"] <= layout["button"]["left"], layout
            assert abs((layout["title"]["top"] + layout["title"]["bottom"]) -
                       (layout["button"]["top"] + layout["button"]["bottom"])) < 2, layout
            assert abs(layout["heading"]["right"] - layout["button"]["right"]) < 1, layout
        request("POST", prefix + "/window/rect", {"width": 1280, "height": 900})
        execute("""
            Object.defineProperty(navigator, 'share', {configurable: true, value: async data => {
                window.sharedInvitation = data;
            }});
            document.querySelector('#share-room').click();
        """)
        wait(lambda: execute("return !!window.sharedInvitation"), "Native sharing did not open")
        invitation = execute("return window.sharedInvitation.url")
        parsed_invitation = urllib.parse.urlsplit(invitation)
        assert parsed_invitation.path == urllib.parse.urlsplit(url).path
        assert not parsed_invitation.query
        assert urllib.parse.parse_qs(parsed_invitation.fragment) == {"join": [room]}
        execute("""
            Object.defineProperty(navigator, 'share', {configurable: true, value: undefined});
            Object.defineProperty(navigator, 'clipboard', {configurable: true, value: {
                writeText: async text => { window.copiedInvitation = text; }
            }});
            document.querySelector('#share-room').click();
        """)
        wait(lambda: execute("return !!window.copiedInvitation"), "Invitation was not copied")
        assert execute("return window.copiedInvitation") == invitation
        execute("""
            navigator.clipboard.writeText = async () => { throw new Error('Clipboard denied'); };
            document.querySelector('#share-room').click();
        """)
        wait(lambda: execute("return !document.querySelector('#invite-link').parentElement.hidden"),
             "Manual copy fallback did not appear")
        assert execute("return document.querySelector('#invite-link').value") == invitation
        assert execute("return document.querySelector('#controls [role=status]').textContent.includes('Could not copy')")
        execute("""
            Object.defineProperty(navigator, 'share', {configurable: true, value: async () => {
                throw new DOMException('Cancelled', 'AbortError');
            }});
            document.querySelector('#share-room').click();
        """)
        wait(lambda: execute("return document.querySelector('#invite-link').parentElement.hidden"),
             "Cancelled share left the manual fallback visible")
        assert execute("return document.querySelector('#controls [role=status]').hidden")
        execute("""
            Object.defineProperty(navigator, 'share', {configurable: true, value: async () => {
                throw new Error('Share failed');
            }});
            document.querySelector('#share-room').click();
        """)
        wait(lambda: execute("return !document.querySelector('#invite-link').parentElement.hidden"),
             "Share failure did not offer manual copying")
        assert execute("return document.querySelector('#invite-link').value") == invitation
        assert execute("return document.querySelector('#controls [role=status]').textContent.includes('Could not open')")
        execute("""
            Object.defineProperty(navigator, 'share', {configurable: true, value: undefined});
            Object.defineProperty(navigator, 'clipboard', {configurable: true, value: undefined});
            document.querySelector('#share-room').click();
        """)
        assert execute("return document.querySelector('#invite-link').value") == invitation
        assert execute("return document.querySelector('#controls [role=status]').textContent.includes('unavailable')")

        host_window = request("GET", prefix + "/window")
        host_credentials = execute("return localStorage.getItem('draw-together')")
        existing_window = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(existing_window)
        other_room = "00000000" if room != "00000000" else "FFFFFFFF"
        navigate(url + "#join=" + other_room)
        wait(lambda: execute("return !document.querySelector('#game').hidden"),
             "Existing room was not restored")
        assert execute("return document.querySelector('#room-code').textContent") == room
        assert execute("return document.querySelector('#join-form [name=code]').value") == other_room
        assert "already in a room" in execute("return document.querySelector('#notice').textContent")
        execute("window.confirm = () => true; document.querySelector('#leave').click()")
        assert execute("return !document.querySelector('#welcome').hidden")
        assert execute("return document.querySelector('#join-form [name=code]').value") == other_room
        assert not execute("return document.querySelector('#notice').textContent")
        execute("localStorage.setItem('draw-together', arguments[0])", host_credentials)
        request("DELETE", prefix + "/window")
        select_window(host_window)
        invite_window = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(invite_window)
        request("POST", prefix + "/goog/cdp/execute", {
            "cmd": "Page.addScriptToEvaluateOnNewDocument",
            "params": {"source": """
                const values = {};
                Object.defineProperty(window, 'localStorage', {value: {
                    getItem: key => values[key] ?? null,
                    setItem: (key, value) => { values[key] = String(value); },
                    removeItem: key => { delete values[key]; }
                }});
            """},
        })
        navigate(url + "#join=invalid")
        assert "invalid room code" in execute("return document.querySelector('#notice').textContent")
        navigate(invitation)
        wait(lambda: execute("return document.querySelector('#join-form [name=code]').value") == room,
             "Invitation did not fill the room code")
        execute("""
            document.querySelector('#join-form [name=name]').value = 'Invited player';
            document.querySelector('#join-form').requestSubmit();
        """)
        wait(lambda: execute("return !document.querySelector('#game').hidden"),
             "Invited player could not join")
        assert execute("return !!document.querySelector('#share-room')"), "Joined player cannot share the room"
        select_window(host_window)
        wait(lambda: execute("return document.querySelector('#scores').textContent.includes('Invited player')"),
             "Invited player did not appear in the room")
        execute("return act('kick', {playerId: state.players.find(player => player.name === 'Invited player').id})")
        wait(lambda: execute("return document.querySelectorAll('#scores li').length") == 1,
             "Test player was not removed")
        execute("""
            const originalAppend = document.head.append.bind(document.head);
            document.head.append = node => {
                if (!node.src.includes('cast_sender.js')) originalAppend(node);
            };
            const session = {sendMessage: (channel, payload) => {
                window.castMessage = {channel, payload};
                return Promise.resolve();
            }};
            const context = {
                addEventListener: (event, listener) => { window.castListener = listener; },
                setOptions: options => { window.castOptions = options; },
                getCurrentSession: () => session,
                requestSession: async () => window.castListener({sessionState: 'started'})
            };
            window.cast = {framework: {
                CastContext: {getInstance: () => context},
                CastContextEventType: {SESSION_STATE_CHANGED: 'changed'},
                SessionState: {SESSION_STARTED: 'started', SESSION_RESUMED: 'resumed', SESSION_ENDED: 'ended'}
            }};
            window.chrome.cast = {AutoJoinPolicy: {ORIGIN_SCOPED: 'origin'}};
            setupCast('TESTAPP');
            window.__onGCastApiAvailable(true);
            document.querySelector('#cast').click();
        """)
        wait(lambda: execute("return !!window.castMessage"), "Cast sender did not send the room")
        assert execute("return window.castOptions.receiverApplicationId") == "TESTAPP"
        assert execute("return window.castMessage.payload.code") == room
        execute("""
            Object.defineProperty(navigator, 'presentation', {value: {}, configurable: true});
            window.PresentationRequest = class {
                constructor(url) { window.presentationUrl = url; }
                async start() {
                    return {send: value => { window.presentationMessage = value; },
                            addEventListener: () => {}};
                }
            };
            document.querySelector('#present').click();
        """)
        wait(lambda: execute("return !!window.presentationMessage"), "Presentation sender did not send the room")
        message = json.loads(execute("return window.presentationMessage"))
        assert message == {"code": room}
        presentation_url = execute("return window.presentationUrl")
        parsed_url = urllib.parse.urlsplit(presentation_url)
        assert parsed_url.path.endswith("/display.html")
        assert parsed_url.query == ""
        assert urllib.parse.parse_qs(parsed_url.fragment) == {"room": [room]}
        execute("""
            const form = document.querySelector('#controls form');
            form.querySelector('input').value = 'Guest';
            form.requestSubmit();
        """)
        wait(lambda: execute("return document.querySelectorAll('#scores li').length") == 2,
             "Player was not added")
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Start game').click()")
        wait(lambda: execute("return document.querySelector('#handover').open"), "Shared device did not request a handover")
        assert not execute("return !!document.querySelector('#controls input[name=answer]')")
        assert execute("return !document.querySelector('#handover').dispatchEvent(new Event('cancel', {cancelable: true}))")
        request("POST", prefix + "/refresh", {})
        wait(lambda: execute("return document.querySelector('#handover').open"), "Handover did not survive refresh")
        execute("document.querySelector('#ready').click()")
        wait(lambda: execute("return !!document.querySelector('#controls input[name=answer]')"),
             "Drawer could not choose a word")
        execute("""
            const input = document.querySelector('#controls input[name=answer]');
            input.value = 'secret word';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return !document.querySelector('#board-wrap').hidden"),
             "Drawing board did not appear")
        for width, height in [(1024, 768), (701, 768), (600, 900), (360, 640), (320, 640)]:
            request("POST", prefix + "/window/rect", {"width": width, "height": height})
            wait(lambda: execute("return innerWidth") == width, "Drawing viewport did not resize")
            layout = execute("""
                const canvas = document.querySelector('#board').getBoundingClientRect();
                const board = document.querySelector('#board-wrap').getBoundingClientRect();
                const tools = document.querySelector('#tools');
                const controls = document.querySelector('#controls').getBoundingClientRect();
                const label = document.querySelector('#room-label');
                const originalLabel = label.textContent;
                label.textContent = 'Room ABCDEFGH';
                const header = document.querySelector('.topbar').getBoundingClientRect();
                const brand = document.querySelector('.brand').getBoundingClientRect();
                const room = label.getBoundingClientRect();
                label.textContent = originalLabel;
                return {canvas: canvas.toJSON(), board: board.toJSON(),
                    tools: tools.getBoundingClientRect().toJSON(),
                    controls: controls.toJSON(), height: innerHeight,
                    header: header.toJSON(), brand: brand.toJSON(), room: room.toJSON(),
                    swatches: Array.from(document.querySelectorAll('.swatch'), swatch => swatch.getBoundingClientRect().toJSON()),
                    palette: document.querySelector('.colour-tools').getBoundingClientRect().toJSON(),
                    drawingTools: document.querySelector('.drawing-tools').getBoundingClientRect().toJSON(),
                    toolButtons: Array.from(document.querySelectorAll('.drawing-tool'), button => button.getBoundingClientRect().toJSON()),
                    toolsClipped: tools.scrollHeight > tools.clientHeight + 1};
            """)
            assert layout["header"]["width"] < width, layout
            assert layout["brand"]["right"] <= layout["room"]["left"] + 1, layout
            assert layout["room"]["right"] <= layout["header"]["right"], layout
            if width > 750:
                assert abs((layout["brand"]["left"] + layout["brand"]["right"]) -
                           (layout["header"]["left"] + layout["header"]["right"])) < 2, layout
            assert layout["board"]["top"] >= 0 and layout["board"]["bottom"] <= layout["height"] + 1, layout
            assert layout["tools"]["bottom"] <= layout["height"] + 1, layout
            assert layout["controls"]["bottom"] <= layout["height"] + 1, layout
            assert layout["canvas"]["width"] >= 150 and layout["canvas"]["height"] >= 90, layout
            assert abs(layout["canvas"]["width"] / layout["canvas"]["height"] - 1000 / 650) < 0.02, layout
            if width == 600:
                assert layout["canvas"]["width"] >= 400, layout
            if width >= 600:
                assert not layout["toolsClipped"], layout
            rows = {}
            for swatch in layout["swatches"]:
                rows.setdefault(round(swatch["top"]), []).append(swatch)
                assert 24 <= swatch["width"] < 44 and 24 <= swatch["height"] < 44, layout
            assert sorted(len(row) for row in rows.values()) == [8, 8], layout
            assert layout["palette"]["right"] <= layout["drawingTools"]["left"], layout
            for tool_button in layout["toolButtons"]:
                assert tool_button["width"] == 44 and tool_button["height"] == 44, layout
            for selector, container in [
                (".drawing-tool[data-tool=brush]", "#tools"),
                (".drawing-tool[data-tool=fill]", "#tools"),
                (".drawing-tool[data-tool=rectangle]", "#tools"),
                (".drawing-tool[data-tool=ellipse]", "#tools"),
                (".swatch[aria-label=White]", "#tools"),
                (".swatch[aria-label=Peach]", "#tools"),
                ("#colour", "#tools"), ("#width", "#tools"), ("#clear", "#tools"),
                ("#controls .winner-list button", "#controls"),
                ("#controls > button", "#controls"),
            ]:
                visible = execute("""
                    const target = document.querySelector(arguments[0]);
                    target.scrollIntoView({block: 'nearest', inline: 'nearest'});
                    const rect = target.getBoundingClientRect();
                    const parent = document.querySelector(arguments[1]).getBoundingClientRect();
                    return rect.left >= parent.left - 1 && rect.right <= parent.right + 1 &&
                        rect.top >= parent.top - 1 && rect.bottom <= parent.bottom + 1 &&
                        rect.top >= 0 && rect.bottom <= innerHeight;
                """, selector, container)
                assert visible, f"{selector} is not reachable at {width}x{height}"
            execute("""
                document.querySelector('#tools').scrollLeft = 0;
                document.querySelector('#controls').scrollTop = 0;
                window.scrollTo(0, 0);
            """)
        request("POST", prefix + "/window/rect", {"width": 1024, "height": 768})
        wait(lambda: execute("return innerWidth === 1024"), "Landscape viewport did not restore")
        execute("document.querySelector('.drawing-tool[data-tool=fill]').focus()")
        request("POST", prefix + "/actions", {"actions": [{
            "type": "key", "id": "keyboard", "actions": [
                {"type": "keyDown", "value": " "}, {"type": "keyUp", "value": " "},
            ],
        }]})
        assert execute("return document.querySelector('.drawing-tool[aria-pressed=true]').dataset.tool") == "fill"
        assert execute("return document.querySelectorAll('.drawing-tool[aria-pressed=true]').length") == 1
        execute("document.querySelector('.drawing-tool[data-tool=brush]').click()")
        assert execute("return document.querySelector('#timer').textContent") == ""
        assert execute("return !!Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Give up')")
        execute("document.querySelector('.swatch[aria-label=Red]').click()")
        assert execute("return document.querySelector('#colour').value") == "#d83f3f"
        assert execute("return document.querySelector('.swatch[aria-label=Red]').getAttribute('aria-pressed')") == "true"
        execute("""
            const picker = document.querySelector('#colour');
            picker.value = '#123456';
            picker.dispatchEvent(new Event('input'));
        """)
        assert execute("return !document.querySelector('.swatch[aria-pressed=true]')")
        execute("document.querySelector('.swatch[aria-label=Red]').click()")
        host_window = request("GET", prefix + "/window")
        automatic_display = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(automatic_display)
        preload = request("POST", prefix + "/goog/cdp/execute", {
            "cmd": "Page.addScriptToEvaluateOnNewDocument",
            "params": {"source": """
                sessionStorage.setItem('draw-together-display', 'DEADBEEF');
                Object.defineProperty(navigator, 'presentation', {value: undefined, configurable: true});
            """},
        })
        navigate(presentation_url)
        check_icons()
        wait(lambda: execute("return !document.querySelector('#display-game').hidden"),
             "Presented display did not automatically join the room")
        assert execute("return document.querySelector('#room-label').textContent") == f"Room {room}"
        assert execute("return location.hash") == ""
        assert execute("return sessionStorage.getItem('draw-together-display')") == room
        assert "secret word" not in execute("return document.body.innerText")
        request("POST", prefix + "/goog/cdp/execute", {
            "cmd": "Page.removeScriptToEvaluateOnNewDocument",
            "params": {"identifier": preload["identifier"]},
        })
        request("POST", prefix + "/refresh", {})
        wait(lambda: execute("return !document.querySelector('#display-game').hidden"),
             "Presented display did not reconnect after refresh")
        assert execute("return document.querySelector('#room-label').textContent") == f"Room {room}"
        navigate(url.rstrip("/") + "/display.html#room=INVALID")
        wait(lambda: execute("return document.querySelector('#notice').textContent.includes('valid room code')"),
             "Invalid presentation room was not reported")
        assert execute("return document.querySelector('#display-game').hidden")
        assert execute("return sessionStorage.getItem('draw-together-display')") is None
        navigate(presentation_url)
        wait(lambda: execute("return !document.querySelector('#display-game').hidden"),
             "Display did not join after a presentation URL change")
        assert execute("return document.querySelector('#room-label').textContent") == f"Room {room}"
        display_window = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(display_window)
        request("POST", prefix + "/goog/cdp/execute", {
            "cmd": "Page.addScriptToEvaluateOnNewDocument",
            "params": {"source": """
                window.stateRequests = [];
                const originalFetch = window.fetch;
                window.fetch = function(url, options) {
                    if (options?.body && JSON.parse(options.body).action === 'state') {
                        window.stateRequests.push(performance.now());
                    }
                    return originalFetch.apply(this, arguments);
                };
            """},
        })
        navigate(url.rstrip("/") + "/display.html")
        execute("""
            document.querySelector('#display-code').value = arguments[0];
            document.querySelector('#display-join').requestSubmit();
        """, room)
        wait(lambda: execute("return !document.querySelector('#board-wrap').hidden"),
             "TV drawing board did not appear")
        wait(lambda: execute("return window.stateRequests.length >= 6"),
             "TV display did not keep polling")
        intervals = execute("""
            const times = window.stateRequests.slice(-4);
            return (times[times.length - 1] - times[0]) / (times.length - 1);
        """)
        assert intervals < 500, f"TV display polls too slowly: {intervals:.0f} ms"
        assert "secret word" not in execute("return document.body.innerText")
        receiver_window = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(receiver_window)
        request("POST", prefix + "/goog/cdp/execute", {
            "cmd": "Page.addScriptToEvaluateOnNewDocument",
            "params": {"source": """
                sessionStorage.removeItem('draw-together-display');
                window.mockPresentation = new EventTarget();
                Object.defineProperty(navigator, 'presentation', {value: {receiver: {
                    connectionList: Promise.resolve({
                        connections: [window.mockPresentation],
                        addEventListener: () => {}
                    })
                }}});
                const originalAppend = Element.prototype.append;
                Element.prototype.append = function(...nodes) {
                    if (nodes[0]?.src?.includes('cast_receiver_framework.js')) {
                        window.cast = {framework: {CastReceiverContext: {
                            getInstance: () => ({
                                addCustomMessageListener: (channel, handler) => {
                                    window.mockReceiverChannel = channel;
                                    window.mockReceiver = handler;
                                },
                                start: () => {}
                            })
                        }}};
                        queueMicrotask(() => nodes[0].onload());
                        return;
                    }
                    return originalAppend.apply(this, nodes);
                };
            """},
        })
        navigate(url.rstrip("/") + "/display.html?cast=1")
        wait(lambda: execute("return !!window.mockReceiver"), "Cast receiver did not initialize")
        assert execute("return window.mockReceiverChannel") == "urn:x-cast:uk.co.awarner.pictionary"
        execute("""
            window.mockPresentation.dispatchEvent(new MessageEvent('message', {
                data: JSON.stringify({code: arguments[0]})
            }));
        """, room)
        wait(lambda: execute("return !document.querySelector('#board-wrap').hidden"),
             "Presentation receiver did not show the room")
        execute("window.mockReceiver({data: {code: 'invalid'}})")
        assert "valid room code" in execute("return document.querySelector('#notice').textContent")
        execute("window.mockReceiver({data: {code: arguments[0]}})", room)
        wait(lambda: execute("return !document.querySelector('#notice').textContent"),
             "Cast receiver did not connect the room")
        assert "secret word" not in execute("return document.body.innerText")
        select_window(host_window)
        position = execute("""
            const canvas = document.querySelector('#board');
            canvas.scrollIntoView({block: 'center'});
            const rect = canvas.getBoundingClientRect();
            return {x: Math.round(rect.left + rect.width * 0.3),
                    y: Math.round(rect.top + rect.height * 0.3)};
        """)
        request("POST", prefix + "/actions", {"actions": [{
            "type": "pointer", "id": "pen", "parameters": {"pointerType": "mouse"},
            "actions": [
                {"type": "pointerMove", "duration": 0, "x": position["x"], "y": position["y"]},
                {"type": "pointerDown", "button": 0},
                {"type": "pointerMove", "duration": 100, "x": position["x"] + 50, "y": position["y"] + 30},
                {"type": "pointerUp", "button": 0},
            ],
        }]})
        select_window(display_window)
        wait(lambda: execute("""
            const pixels = document.querySelector('#board').getContext('2d')
                .getImageData(0, 0, 1000, 650).data;
            for (let i = 0; i < pixels.length; i += 4) {
                if (pixels[i] > 150 && pixels[i + 1] < 120 && pixels[i + 2] < 120 && pixels[i + 3] > 0) return true;
            }
            return false;
        """), "Selected swatch colour did not reach the TV display")
        select_window(host_window)
        execute("document.querySelector('#clear').click()")
        select_window(display_window)
        wait(lambda: execute("""
            const pixels = document.querySelector('#board').getContext('2d')
                .getImageData(0, 0, 1000, 650).data;
            return !pixels.some((value, index) => index % 4 === 3 && value > 0);
        """), "Cleared drawing remained on the TV display")
        select_window(host_window)
        wait(lambda: execute("return !canvasState.strokes.length"), "Host clear did not synchronize")

        def draw_tool(tool, colour, start, end=None, cancel=False):
            position = execute("""
                document.querySelector(`.drawing-tool[data-tool=\"${arguments[0]}\"]`).click();
                const picker = document.querySelector('#colour');
                picker.value = arguments[1];
                picker.dispatchEvent(new Event('input'));
                const canvas = document.querySelector('#board');
                canvas.scrollIntoView({block: 'center'});
                const rect = canvas.getBoundingClientRect();
                return {x: rect.left, y: rect.top, width: rect.width, height: rect.height};
            """, tool, colour)
            x = round(position["x"] + position["width"] * start[0])
            y = round(position["y"] + position["height"] * start[1])
            actions = [
                {"type": "pointerMove", "duration": 0, "x": x, "y": y},
                {"type": "pointerDown", "button": 0},
            ]
            if end is not None:
                actions.append({
                    "type": "pointerMove", "duration": 150,
                    "x": round(position["x"] + position["width"] * end[0]),
                    "y": round(position["y"] + position["height"] * end[1]),
                })
            if not cancel:
                actions.append({"type": "pointerUp", "button": 0})
            request("POST", prefix + "/actions", {"actions": [{
                "type": "pointer", "id": "pen", "parameters": {"pointerType": "mouse"},
                "actions": actions,
            }]})
            if cancel:
                execute("""
                    document.querySelector('#board').dispatchEvent(new PointerEvent('pointercancel', {
                        pointerId: pointerId, bubbles: true
                    }));
                """)
                request("DELETE", prefix + "/actions")

        def pixels():
            return execute("""
                const context = document.querySelector('#board').getContext('2d');
                return [[400, 260], [50, 50], [800, 130], [800, 260]].map(([x, y]) =>
                    Array.from(context.getImageData(x, y, 1, 1).data));
            """)

        draw_tool("rectangle", "#000000", (0.65, 0.65), (0.15, 0.15))
        wait(lambda: execute("return canvasState.strokes.length") == 1, "Rectangle was not saved")
        # A cancelled preview must neither replace the committed drawing nor be sent.
        before_cancel = execute("return canvas.toDataURL()")
        draw_tool("ellipse", "#2b65d9", (0.1, 0.1), (0.9, 0.9), cancel=True)
        assert execute("return canvas.toDataURL()") == before_cancel
        assert execute("return canvasState.strokes.length") == 1
        draw_tool("fill", "#f28bb6", (0.4, 0.4))
        draw_tool("ellipse", "#2b65d9", (0.7, 0.2), (0.9, 0.6))
        wait(lambda: execute("return canvasState.strokes.length") == 3, "Shape and fill were not saved")
        expected_pixels = pixels()
        assert expected_pixels[0] == [242, 139, 182, 255], expected_pixels
        assert expected_pixels[1] == [0, 0, 0, 0], expected_pixels
        assert expected_pixels[2][2] > 150 and expected_pixels[2][3] > 0, expected_pixels
        assert expected_pixels[3] == [0, 0, 0, 0], expected_pixels
        host_image = execute("return canvas.toDataURL()")
        select_window(display_window)
        wait(lambda: execute("return canvasState.strokes.length") == 3, "TV did not receive shapes and fill")
        assert pixels() == expected_pixels
        assert execute("return document.querySelector('#board').toDataURL()") == host_image
        request("POST", prefix + "/refresh", {})
        wait(lambda: execute("return canvasState?.strokes.length") == 3, "TV did not replay the drawing")
        assert pixels() == expected_pixels
        select_window(host_window)
        request("POST", prefix + "/refresh", {})
        wait(lambda: execute("return canvasState?.strokes.length") == 3, "Drawer did not replay the drawing")
        assert pixels() == expected_pixels
        execute("document.querySelector('#clear').click()")
        wait(lambda: execute("return !canvasState.strokes.length"), "Clear did not remove tool operations")
        # The bottom-right edge is a valid seed; repeated same-colour fills must terminate.
        execute("""
            const test = document.createElement('canvas');
            test.width = 1000;
            test.height = 650;
            const fill = {type: 'fill', color: '#8b5135', width: 5, points: [[1, 1]]};
            drawStroke(test, fill);
            drawStroke(test, fill);
            const context = test.getContext('2d');
            if (!Array.from(context.getImageData(0, 0, 1000, 650).data).every((v, i) =>
                v === [139, 81, 53, 255][i % 4])) throw new Error('Edge fill did not cover blank paper');
            drawStroke(test, {...fill, color: '#ffffff'});
            if (context.getImageData(500, 300, 1, 1).data.some(v => v !== 255)) {
                throw new Error('White fill did not replace the previous colour');
            }
            context.clearRect(0, 0, test.width, test.height);
            drawStroke(test, {type: 'ellipse', color: '#000000', width: 5, points: [[0.2, 0.2], [0.8, 0.8]]});
            drawStroke(test, {...fill, points: [[0.5, 0.5]]});
            const inside = context.getImageData(500, 325, 1, 1).data;
            const outside = context.getImageData(0, 0, 1, 1).data;
            if (inside[0] !== 139 || inside[3] !== 255 || outside[3] !== 0) {
                throw new Error('Fill leaked through the ellipse outline');
            }
        """)
        winner = execute("return document.querySelector('#controls .winner-list li span').textContent")
        execute("document.querySelector('#controls .winner-list button').click()")
        wait(lambda: execute("return document.querySelector('#controls').textContent.includes('secret word')"),
             "Manual score did not end the turn")
        select_window(display_window)
        wait(lambda: execute("return document.querySelector('#reveal').textContent.includes('secret word')"),
             "TV did not reveal the answer")
        assert execute("return document.querySelector('#winner-banner').textContent") == f"{winner} got it!"
        assert execute("""
            const card = document.querySelector('#display-details').getBoundingClientRect();
            const layout = document.querySelector('#display-layout').getBoundingClientRect();
            return Math.abs((card.left + card.right) - (layout.left + layout.right)) < 2;
        """), "TV scoreboard is not centred"
        assert "Guest" in execute("return document.querySelector('#scores').innerText")
        previous_count = execute("return window.stateRequests.length")
        wait(lambda: execute("return window.stateRequests.length") >= previous_count + 4,
             "TV display did not continue polling between turns")
        intervals = execute("""
            const times = window.stateRequests.slice(-3);
            return (times[times.length - 1] - times[0]) / (times.length - 1);
        """)
        assert intervals >= 800, f"TV display polls unnecessarily fast between turns: {intervals:.0f} ms"
        select_window(host_window)
        wait(lambda: execute("return !!Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Next turn')"),
             "Next turn control did not appear")
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Next turn').click()")
        wait(lambda: execute("return document.querySelector('#handover').open"), "Second drawer did not get a handover")
        execute("document.querySelector('#ready').click()")
        wait(lambda: execute("return !!document.querySelector('#controls input[name=answer]')"),
             "Second drawer could not choose a word")
        execute("""
            const input = document.querySelector('#controls input[name=answer]');
            input.value = 'second word';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return !!Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Give up')"),
             "Second turn did not start")
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Give up').click()")
        wait(lambda: execute("return !!Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Final scores')"),
             "Final scores control did not appear")
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Final scores').click()")
        wait(lambda: execute("return !!Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Restart game')"),
             "Restart button did not appear")
        check_fireworks()
        select_window(display_window)
        wait(lambda: execute("return document.querySelector('#phase-label').textContent === 'Game over'"),
             "TV did not show final scores")
        assert execute("return document.querySelector('#winner-banner').textContent") == f"Winner: {winner}"
        assert execute("return !document.querySelector('#fireworks').hidden")
        check_fireworks()
        assert execute("return document.querySelector('#scores .score-winner').textContent.includes(arguments[0])", winner)
        request("POST", prefix + "/goog/cdp/execute", {
            "cmd": "Emulation.setEmulatedMedia",
            "params": {"features": [{"name": "prefers-reduced-motion", "value": "reduce"}]},
        })
        assert execute("return getComputedStyle(document.querySelector('#fireworks')).display") == "none"
        select_window(host_window)
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Restart game').click()")
        wait(lambda: execute("return !!document.querySelector('#controls select[name=mode]')"),
             "Restart did not return to the lobby")
        assert execute("return document.querySelector('#fireworks').hidden")
        assert execute("return document.querySelector('#room-code').textContent") == room
        assert execute("return Array.from(document.querySelectorAll('#scores strong')).every(score => score.textContent === '0')")
        assert execute("return document.querySelector('#controls select[name=mode]').value") == "manual"
        select_window(display_window)
        wait(lambda: execute("return document.querySelector('#phase-label').textContent === 'Waiting room'"),
             "TV display did not return to the lobby")
        select_window(host_window)
        execute("""
            const mode = document.querySelector('#controls select[name=mode]');
            mode.value = 'timed';
            mode.dispatchEvent(new Event('change'));
            document.querySelector('#controls input[name=seconds]').value = '45';
            document.querySelector('#controls input[name=turns]').value = '2';
            mode.form.requestSubmit();
        """)
        wait(lambda: execute("return document.querySelector('#handover').open"), "Restarted shared device did not get a handover")
        execute("document.querySelector('#ready').click()")
        wait(lambda: execute("return !!document.querySelector('#controls input[name=answer]')"),
             "Restarted game did not start with the first drawer")
        execute("""
            const input = document.querySelector('#controls input[name=answer]');
            input.value = 'new word';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return /^0:4[0-5]$/.test(document.querySelector('#timer').textContent)"),
             "Updated timed settings did not apply")

        players = execute("""
            async function call(action, data, token = '') {
                const response = await fetch('api.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-Game-Token': token},
                    body: JSON.stringify({action, ...data})
                });
                if (!response.ok) throw new Error(await response.text());
                return response.json();
            }
            return (async () => {
                const host = await call('create', {name: 'Host', mode: 'manual', seconds: 60, turns: 1});
                const guest = await call('join', {code: host.code, name: 'Guest'});
                await call('add', {code: host.code, name: 'Shared'}, host.token);
                return {host, guest: {code: host.code, token: guest.token}};
            })();
        """)
        execute("localStorage.setItem('draw-together', JSON.stringify(arguments[0]))", players["host"])
        second_host = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(second_host)
        navigate(url)
        wait(lambda: execute("return !document.querySelector('#game').hidden"), "Second host did not join")
        execute("localStorage.setItem('draw-together', JSON.stringify(arguments[0]))", players["guest"])
        guest_window = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(guest_window)
        navigate(url)
        wait(lambda: execute("return !document.querySelector('#game').hidden"), "Guest did not join on their device")
        execute("""
            document.querySelector('#player-management').open = true;
            const form = document.querySelector('#player-list form');
            form.querySelector('input').value = 'Artist';
            form.requestSubmit();
        """)
        execute("""
            const form = document.querySelector('#controls form');
            form.querySelector('input').value = 'Buddy';
            form.requestSubmit();
        """)
        select_window(second_host)
        wait(lambda: execute("return document.querySelector('#scores').textContent.includes('Artist') && document.querySelector('#scores').textContent.includes('Buddy')"),
             "Guest rename and shared player did not reach the host")
        execute("""
            document.querySelector('#player-management').open = true;
            const select = document.querySelector('#player-list select');
            select.value = Array.from(select.options).find(option => option.textContent === 'Buddy').value;
            select.form.requestSubmit();
        """)
        select_window(guest_window)
        wait(lambda: execute("return document.querySelector('#transfer-status').textContent.includes('Move Buddy')"),
             "Transfer approval did not appear on the current device")
        assert execute("return state.myPlayerIds.length") == 2
        execute("Array.from(document.querySelectorAll('#transfer-status button')).find(b => b.textContent === 'Approve move').click()")
        wait(lambda: execute("return state.myPlayerIds.length === 1"), "Approved player did not leave the old device")
        select_window(second_host)
        wait(lambda: execute("return document.querySelector('#transfer-status').textContent.includes('Buddy now uses this device')"),
             "Transfer approval did not reach the new device")
        execute("Array.from(document.querySelectorAll('#transfer-status button')).find(b => b.textContent === 'Dismiss').click()")
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Start game').click()")
        wait(lambda: execute("return state.phase === 'choosing'"), "Game did not start")
        current_turn = execute("return state.turn")
        for _ in range(4):
            select_window(guest_window)
            wait(lambda: execute("return state.phase === 'choosing' && state.turn === arguments[0]", current_turn),
                 "A drawer was not selected")
            if execute("return !!document.querySelector('#controls input[name=answer]')"):
                break
            select_window(second_host)
            wait(lambda: execute("return document.querySelector('#handover').open"), "Shared host device did not show a handover")
            execute("document.querySelector('#handover-skip').click()")
            wait(lambda: execute("return !!Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Next turn')"),
                 "Skipped turn did not end")
            execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Next turn').click()")
            wait(lambda: execute("return state.phase === 'choosing' && state.turn > arguments[0]", current_turn),
                 "Next turn did not begin")
            current_turn = execute("return state.turn")
        select_window(guest_window)
        wait(lambda: execute("return !!document.querySelector('#controls input[name=answer]')"), "Guest drawer could not choose a word")
        execute("""
            const input = document.querySelector('#controls input[name=answer]');
            input.value = 'Second';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return !!document.querySelector('#controls .winner-list button')"),
             "Guest drawer did not see the scoring list")
        execute("""
            Array.from(document.querySelectorAll('#controls .winner-list li'))
                .find(item => item.textContent.includes('Host')).querySelector('button').click();
        """)
        wait(lambda: execute("return document.querySelector('#controls').textContent.includes('Host got it!')"),
             "Guest drawer could not award a point")
        select_window(second_host)
        wait(lambda: execute("return document.querySelector('#controls').textContent.includes('Host got it!')"),
             "Guest award did not reach the host")
        execute("""
            window.confirm = () => true;
            document.querySelector('#player-management').open = true;
            Array.from(document.querySelectorAll('#player-list form'))
                .find(form => form.querySelector('input')?.value === 'Artist')
                .querySelector('.kick-button').click();
        """)
        select_window(guest_window)
        wait(lambda: execute("return !document.querySelector('#welcome').hidden && document.querySelector('#notice').textContent.includes('removed')"),
             "Removed player was not returned to the welcome screen")

        tie_room = execute("""
            async function call(action, data, token = '') {
                const response = await fetch('api.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-Game-Token': token},
                    body: JSON.stringify({action, ...data})
                });
                if (!response.ok) throw new Error(await response.text());
                return response.json();
            }
            return (async () => {
                const host = await call('create', {name: 'Host', mode: 'manual', seconds: 60, turns: 1});
                const base = {code: host.code, turn: 0};
                await call('add', {...base, name: 'Guest'}, host.token);
                const state = await call('state', base);
                await call('start', base, host.token);
                const first = await call('state', base, host.token);
                if (first.needsReady) await call('ready', base, host.token);
                await call('choose', {...base, answer: 'First'}, host.token);
                await call('correct', {...base, playerId: state.players.find(p => p.id !== first.drawerId).id}, host.token);
                await call('next', base, host.token);
                base.turn++;
                const second = await call('state', base, host.token);
                if (second.needsReady) await call('ready', base, host.token);
                await call('choose', {...base, answer: 'Second'}, host.token);
                await call('correct', {...base, playerId: state.players.find(p => p.id !== second.drawerId).id}, host.token);
                await call('next', base, host.token);
                return host.code;
            })();
        """)
        tie_window = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(tie_window)
        navigate(url.rstrip("/") + "/display.html#room=" + tie_room)
        wait(lambda: execute("return document.querySelector('#phase-label').textContent === 'Game over'"),
             "Tied final scores did not appear")
        assert execute("return document.querySelector('#winner-banner').textContent") == "Winners: Host, Guest"
        assert execute("return document.querySelectorAll('#scores .score-winner').length") == 2
        assert execute("return !document.querySelector('#fireworks').hidden")

        guess_players = execute("""
            async function call(action, data, token = '') {
                const response = await fetch('api.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-Game-Token': token},
                    body: JSON.stringify({action, ...data})
                });
                if (!response.ok) throw new Error(await response.text());
                return response.json();
            }
            return (async () => {
                const host = await call('create', {name: 'Host', mode: 'timed', seconds: 60, turns: 1});
                const guest = await call('join', {code: host.code, name: 'Guest'});
                await call('add', {code: host.code, name: 'Buddy'}, guest.token);
                return {host, guest: {code: host.code, token: guest.token}};
            })();
        """)
        execute("localStorage.setItem('draw-together', JSON.stringify(arguments[0]))", guess_players["host"])
        guess_host = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(guess_host)
        navigate(url)
        wait(lambda: execute("return !document.querySelector('#game').hidden"), "Guessing host did not join")
        execute("localStorage.setItem('draw-together', JSON.stringify(arguments[0]))", guess_players["guest"])
        guess_guest = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(guess_guest)
        navigate(url)
        wait(lambda: execute("return !document.querySelector('#game').hidden"), "Shared guessing device did not join")
        select_window(guess_host)
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Start game').click()")
        wait(lambda: execute("return state.phase === 'choosing'"), "Timed game did not start")
        for _ in range(3):
            if execute("return state.isDrawer"):
                break
            current_turn = execute("return state.turn")
            execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Skip this turn').click()")
            wait(lambda: execute("return state.phase === 'between'"), "Timed turn was not skipped")
            execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Next turn').click()")
            wait(lambda: execute("return state.phase === 'choosing' && state.turn > arguments[0]", current_turn),
                 "Timed game did not advance")
        assert execute("return state.isDrawer"), "Host never received the drawing turn"
        execute("""
            const input = document.querySelector('#controls input[name=answer]');
            input.value = 'Star';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return document.body.classList.contains('drawing-mode')"),
             "Timed drawer tools did not appear")
        draw_tool("rectangle", "#000000", (0.15, 0.15), (0.65, 0.65))
        draw_tool("fill", "#f28bb6", (0.4, 0.4))
        select_window(guess_guest)
        wait(lambda: execute("return !!document.querySelector('#controls input[name=guess]')"), "Shared device did not get a guess form")
        wait(lambda: execute("return canvasState?.strokes.length") == 2, "Player did not receive shapes and fill")
        assert pixels()[0] == [242, 139, 182, 255], "Player did not render the filled rectangle"
        for width, height in [(1024, 768), (600, 900), (360, 640)]:
            request("POST", prefix + "/window/rect", {"width": width, "height": height})
            wait(lambda: execute("return innerWidth") == width, "Viewer viewport did not resize")
            layout = execute("""
                const board = document.querySelector('#board').getBoundingClientRect();
                const scores = document.querySelector('#scores').getBoundingClientRect();
                const controls = document.querySelector('#controls').getBoundingClientRect();
                return {board: board.toJSON(), scores: scores.toJSON(), controls: controls.toJSON(),
                    viewer: document.body.classList.contains('viewing-mode'),
                    overflow: document.documentElement.scrollWidth > innerWidth, height: innerHeight};
            """)
            assert layout["viewer"] and not layout["overflow"], layout
            assert layout["board"]["height"] <= layout["height"] * 0.35, layout
            assert abs(layout["board"]["width"] / layout["board"]["height"] - 1000 / 650) < 0.02, layout
            assert layout["controls"]["top"] < layout["height"], layout
            assert layout["scores"]["top"] < layout["height"], layout
        execute("""
            const select = document.querySelector('#controls select');
            select.value = Array.from(select.options).find(option => option.textContent === 'Buddy').value;
            const input = document.querySelector('#controls input[name=guess]');
            input.value = 'Star';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return document.querySelector('#controls').textContent.includes('Buddy got it!')"),
             "The selected shared-device player did not win the point")

        pending_move = execute("""
            async function call(action, data, token = '') {
                const response = await fetch('api.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-Game-Token': token},
                    body: JSON.stringify({action, ...data})
                });
                if (!response.ok) throw new Error(await response.text());
                return response.json();
            }
            return (async () => {
                const host = await call('create', {name: 'Host', mode: 'manual', seconds: 60, turns: 1});
                const guest = await call('join', {code: host.code, name: 'Guest'});
                await call('add', {code: host.code, name: 'Host friend'}, host.token);
                await call('add', {code: host.code, name: 'Guest friend'}, guest.token);
                const lobby = await call('state', {code: host.code});
                await call('start', {code: host.code, turn: 0}, host.token);
                const turn = await call('state', {code: host.code});
                const hostIds = lobby.players.filter(p => p.name === 'Host' || p.name === 'Host friend').map(p => p.id);
                const hostDraws = hostIds.includes(turn.drawerId);
                return {code: host.code, turn: turn.turn, playerId: turn.drawerId,
                    source: hostDraws ? host.token : guest.token, target: hostDraws ? guest.token : host.token};
            })();
        """)
        execute("localStorage.setItem('draw-together', JSON.stringify({code: arguments[0].code, token: arguments[0].source}))", pending_move)
        pending_window = request("POST", prefix + "/window/new", {"type": "tab"})["handle"]
        select_window(pending_window)
        navigate(url)
        wait(lambda: execute("return document.querySelector('#handover').open"), "Pending drawer did not see a handover")
        execute("""
            return fetch('api.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-Game-Token': arguments[0].target},
                body: JSON.stringify({action: 'transfer_request', code: arguments[0].code, playerId: arguments[0].playerId})
            }).then(response => { if (!response.ok) throw new Error('Transfer request failed'); });
        """, pending_move)
        wait(lambda: execute("return !!Array.from(document.querySelectorAll('#handover-transfers button')).find(b => b.textContent === 'Approve move')"),
             "Transfer could not be approved while the ready dialog was open")
        assert not execute("return !!document.querySelector('#controls input[name=answer]')")
        request_id = execute("return state.incomingTransfers[0].id")
        execute("""
            const approve = Array.from(document.querySelectorAll('#handover-transfers button'))
                .find(button => button.textContent === 'Approve move');
            return fetch('api.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-Game-Token': arguments[0].target},
                body: JSON.stringify({action: 'transfer_cancel', code: arguments[0].code, requestId: arguments[1]})
            }).then(response => {
                if (!response.ok) throw new Error('Transfer cancellation failed');
                approve.click();
            });
        """, pending_move, request_id)
        wait(lambda: execute("return document.querySelector('#handover-error').textContent.includes('not found')"),
             "Transfer errors were not visible inside the handover")
        execute("""
            return fetch('api.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-Game-Token': arguments[0].target},
                body: JSON.stringify({action: 'transfer_request', code: arguments[0].code, playerId: arguments[0].playerId})
            }).then(response => { if (!response.ok) throw new Error('Transfer request failed'); });
        """, pending_move)
        wait(lambda: execute("return state.incomingTransfers.length === 1 && state.incomingTransfers[0].id !== arguments[0]", request_id),
             "New transfer request did not appear")
        execute("Array.from(document.querySelectorAll('#handover-transfers button')).find(b => b.textContent === 'Approve move').click()")
        wait(lambda: execute("return !document.querySelector('#handover').open"),
             "The old device retained the pending handover after transfer")
        target_state = execute("""
            return fetch('api.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-Game-Token': arguments[0].target},
                body: JSON.stringify({action: 'state', code: arguments[0].code})
            }).then(response => response.json());
        """, pending_move)
        assert target_state["needsReady"] and "suggestions" not in target_state
        for handle, welcome, game, storage, key in [
            (guess_host, "#welcome", "#game", "localStorage", "draw-together"),
            (tie_window, "#display-join", "#display-game", "sessionStorage", "draw-together-display"),
        ]:
            select_window(handle)
            execute("""
                const originalFetch = window.fetch;
                window.fetch = (url, options) => {
                    if (options?.body && JSON.parse(options.body).action === 'state') {
                        return Promise.resolve(new Response(JSON.stringify({
                            error: 'Room not found or expired. Please create or join another room.',
                            code: 'ROOM_NOT_FOUND'
                        }), {status: 404, headers: {'Content-Type': 'application/json'}}));
                    }
                    return originalFetch(url, options);
                };
            """)
            wait(lambda: execute("return !document.querySelector(arguments[0]).hidden", welcome),
                 "Expired room did not return to the join screen")
            assert execute("return document.querySelector(arguments[0]).hidden", game)
            assert execute("return window[arguments[0]].getItem(arguments[1])", storage, key) is None
            assert "expired" in execute("return document.querySelector('#notice').textContent")
        print("Browser host and TV display test passed.")
    finally:
        if session:
            request("DELETE", f"/session/{session}")
        process.terminate()
        process.wait(timeout=10)
