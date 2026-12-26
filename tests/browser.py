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

        navigate(url)
        execute("""
            document.querySelector('#create-form [name=name]').value = 'Host';
            document.querySelector('#mode').value = 'manual';
            document.querySelector('#create-form').requestSubmit();
        """)
        wait(lambda: execute("return !document.querySelector('#game').hidden"), "Room was not created")
        room = execute("return document.querySelector('#room-code').textContent")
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
        wait(lambda: execute("return !!document.querySelector('#controls input[name=answer]')"),
             "Drawer could not choose a word")
        execute("""
            const input = document.querySelector('#controls input[name=answer]');
            input.value = 'secret word';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return !document.querySelector('#board-wrap').hidden"),
             "Drawing board did not appear")
        request("POST", prefix + "/window/rect", {"width": 1024, "height": 768})
        wait(lambda: execute("return innerWidth === 1024"), "Landscape viewport did not resize")
        canvas_width = execute("return document.querySelector('#board').getBoundingClientRect().width / innerWidth")
        assert canvas_width >= 0.70, f"Drawing pad is too narrow: {canvas_width:.0%} of the viewport"
        request("POST", prefix + "/window/rect", {"width": 600, "height": 900})
        wait(lambda: execute("return innerWidth === 600"), "Portrait viewport did not resize")
        canvas_width = execute("return document.querySelector('#board').getBoundingClientRect().width / innerWidth")
        assert canvas_width >= 0.90, f"Portrait drawing pad is too narrow: {canvas_width:.0%} of the viewport"
        request("POST", prefix + "/window/rect", {"width": 1024, "height": 768})
        wait(lambda: execute("return innerWidth === 1024"), "Landscape viewport did not restore")
        assert execute("return document.querySelector('#timer').textContent") == ""
        assert execute("return !!Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Give up')")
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
            return pixels.some((value, index) => index % 4 === 3 && value > 0);
        """), "Drawing did not reach the TV display")
        select_window(host_window)
        execute("document.querySelector('#clear').click()")
        select_window(display_window)
        wait(lambda: execute("""
            const pixels = document.querySelector('#board').getContext('2d')
                .getImageData(0, 0, 1000, 650).data;
            return !pixels.some((value, index) => index % 4 === 3 && value > 0);
        """), "Cleared drawing remained on the TV display")
        select_window(host_window)
        execute("""
            const select = document.querySelector('#controls select');
            select.value = select.options[1].value;
            select.form.requestSubmit();
        """)
        wait(lambda: execute("return document.querySelector('#controls').textContent.includes('secret word')"),
             "Manual score did not end the turn")
        select_window(display_window)
        wait(lambda: execute("return document.querySelector('#reveal').textContent.includes('secret word')"),
             "TV did not reveal the answer")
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
        execute("Array.from(document.querySelectorAll('#controls button')).find(b => b.textContent === 'Restart game').click()")
        wait(lambda: execute("return !!document.querySelector('#controls select[name=mode]')"),
             "Restart did not return to the lobby")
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
        wait(lambda: execute("return !!document.querySelector('#controls input[name=answer]')"),
             "Restarted game did not start with the first drawer")
        execute("""
            const input = document.querySelector('#controls input[name=answer]');
            input.value = 'new word';
            input.form.requestSubmit();
        """)
        wait(lambda: execute("return /^0:4[0-5]$/.test(document.querySelector('#timer').textContent)"),
             "Updated timed settings did not apply")
        print("Browser host and TV display test passed.")
    finally:
        if session:
            request("DELETE", f"/session/{session}")
        process.terminate()
        process.wait(timeout=10)
