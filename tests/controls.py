"""Exercise the room controls with isolated session and WebSocket fixtures."""
import json
import shutil
import threading
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


def room_connection(socket, messages):
    def send(path, data):
        socket.send(json.dumps({"path": path, "data": data}))

    def receive(raw):
        event = json.loads(raw)
        messages.append(event)
        if event["path"] == "user/login":
            send("user/login", {})
            send("user/add", {"account": 1, "username": "Mia", "isMe": True})
        elif event["path"] == "room/state":
            send("room/state", {
                "role": "admin",
                "rules": {"pencil": True, "brush": True, "change": True, "exclusive": True, "size": 2},
                "palettes": [{"account": 1, "name": "Mia", "color": "#2e9e4f",
                              "palette": json.dumps(["#2e9e4f", "#f2c230"])}],
            })
        elif event["path"] == "paint":
            send("paint", event["data"])
        elif event["path"] == "paint/undo":
            last = next(m["data"] for m in reversed(messages) if m["path"] == "paint")
            send("paint/undo", {"account": 1, "gesture": last["gesture"]})
        elif event["path"] in ("room/snapshots","room/snapshot-save"):
            send("room/snapshots", {"entries":[{"id":7,"name":"Erste Skizze","kind":"manual","created":1000,"author":"Mia"}],
                                    "selected":7,"action":event["path"]})
        elif event["path"] == "room/list":
            send("room/list", {"rooms": [{"title": "Testraum", "id": "main"}]})

    socket.on_message(receive)


def check_controls(browser, url, width):
    page = browser.new_page(viewport={"width": width, "height": 844})
    errors = []
    messages = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.route("**/auth/session", lambda route: route.fulfill(content_type="application/json", body="null"))
    page.route("**/auth/providers", lambda route: route.fulfill(json=["google", "facebook", "github"]))
    page.goto(url)
    expect(page.get_by_role("link", name="Weiter mit Google")).to_have_attribute("href", "/auth/login/google")
    assert page.evaluate("""async () => {
        await document.fonts.ready;
        return [...document.fonts].every(font => font.status === 'loaded');
    }""")

    page.route("**/auth/email/register", lambda route: route.fulfill(status=204))
    page.get_by_label("Anzeigename").fill("Mia")
    page.get_by_label("E-Mail-Adresse", exact=True).fill("mia@example.org")
    page.get_by_label("Passwort", exact=True).fill("persoenlich-123")
    page.locator("input[name=consent]").check()
    page.get_by_role("button", name="Mit E-Mail registrieren", exact=True).click()
    expect(page.get_by_role("heading", name="Bestätige deine E-Mail-Adresse")).to_be_visible()
    expect(page.locator("#entry-info")).to_contain_text("mia@example.org")
    page.locator("#confirmed").click()
    expect(page.locator("#paint-room-login output")).to_contain_text("Bestätigungslink")

    page.unroute("**/auth/session")
    page.route("**/auth/session", lambda route: route.fulfill(json={"id": 1, "name": "Mia"}))
    page.route_web_socket("**/socket", lambda socket: room_connection(socket, messages))
    page.route("**/auth/rooms", lambda route: route.fulfill(json=[{
        "id":"main","title":"Testraum","public":1,"role":"artist","visited":1,"members":1,"viewers":0,"artists":1
    }]))
    page.reload()
    page.get_by_role("button", name="Neuer Raum").click()
    expect(page.locator("#new-dialog")).to_be_visible()
    page.keyboard.press("Escape")
    page.get_by_role("link", name="Testraum", exact=False).filter(has_text="Fortsetzen").click()
    page.locator("#ink").click()
    page.get_by_role("radio", name="14 px", exact=True).focus()
    page.keyboard.press("Space")
    expect(page.locator("#pen")).to_be_visible()
    page.locator(".swatch-choice").filter(has_text="Sonnengelb").click()
    if width == 390:
        expect(page.locator("#pen")).to_be_hidden()
        chip = page.locator("#tool-status")
        eraser = page.locator("#tool-erase")
        pen = page.locator("#tool-pen")
        expect(chip).to_contain_text("14 px")
        eraser.click()
        expect(chip).to_contain_text("Radierer aktiv")
        point = page.locator("#table").bounding_box()
        page.mouse.move(width / 2, point["y"] + point["height"] / 2)
        page.mouse.down()
        expect(page.locator("#eraser-ring")).to_be_visible()
        page.mouse.up()
        expect(page.locator("#eraser-ring")).to_be_hidden()
        touch = page.context.new_cdp_session(page)
        touch.send("Emulation.setTouchEmulationEnabled", {"enabled": True})
        touch.send("Input.dispatchTouchEvent", {"type": "touchStart", "touchPoints": [
            {"x": width / 2, "y": point["y"] + point["height"] / 2}
        ]})
        expect(page.locator("#eraser-ring")).to_be_visible()
        touch.send("Input.dispatchTouchEvent", {"type": "touchCancel", "touchPoints": []})
        expect(page.locator("#eraser-ring")).to_be_hidden()
        touch.detach()
        chip.click()
        expect(pen).to_have_attribute("aria-pressed", "true")
        eraser.click()
        page.locator("#ink").click()
        page.locator(".swatch-choice").filter(has_text="Sonnengelb").click()
        expect(pen).to_have_attribute("aria-pressed", "true")
        page.locator("#more-tools").click()
        expect(page.locator("#pen")).to_be_hidden()
        expect(page.locator("#mobile-redo")).to_be_disabled()
        page.locator("#extras").get_by_role("radio", name="Linie").click()
        page.reload()
        expect(page.locator("#tool-line")).to_have_attribute("aria-pressed", "true")
        expect(page.locator("#toolbar button:visible").nth(1)).to_have_id("tool-pen")
        pen.click()
        page.locator("#tool-line").click()
        page.locator("#ink").click()
        page.get_by_role("radio", name="14 px", exact=True).check()
        page.keyboard.press("Escape")
    else:
        page.locator("#tool-line").click()
        page.locator("#plus").click()
        expect(page.locator("#zoom output")).to_have_text("120 %")
    page.keyboard.press("Escape")
    bounds = page.locator("#table").bounding_box()
    x, y = width / 2, bounds["y"] + bounds["height"] / 2
    page.mouse.move(x, y)
    page.mouse.down()
    page.mouse.move(x + 25, y + 10)
    page.mouse.up()
    page.wait_for_function("document.querySelector('#tool-line').getAttribute('aria-pressed') === 'true'")
    assert any(m["path"] == "paint" and m["data"]["type"] == "line"
               and m["data"]["width"] == 14 for m in messages)
    def choose(tool, label):
        if width == 390:
            page.locator("#more-tools").click()
            page.locator("#extras").get_by_role("radio", name=label, exact=True).click()
        else:
            page.locator("#tool-" + tool).click()
        page.keyboard.press("Escape")

    # Erase an actual line by touching beside its midpoint. Sample the bitmap
    # before and after the server echo, including on the zoomed desktop canvas.
    sheet = page.locator("canvas").bounding_box()
    px = int((x + 12 - sheet["x"]) * 1600 / sheet["width"])
    py = int((y + 5 - sheet["y"]) * 1000 / sheet["height"])
    alpha = f"document.querySelector('canvas').getContext('2d').getImageData({px},{py},1,1).data[3]"
    page.wait_for_function(alpha + " > 0")
    choose("erase", "Radierer")
    page.mouse.click(x + 12, y + 5 + 25 * sheet["height"] / 1000)
    page.wait_for_function(alpha + " === 0")
    assert any(m["path"] == "paint" and m["data"]["type"] == "eraser"
               and m["data"]["width"] == 68 for m in messages)
    choose("shape", "Formen")
    page.locator("#ink").click()
    expect(page.get_by_role("radio", name="Rechteck")).to_be_checked()
    page.get_by_role("radio", name="Dreieck").check()
    page.keyboard.press("Escape")
    if width == 390:
        expect(page.locator("#tool-status")).to_contain_text("Dreieck")
    page.mouse.move(x, y)
    page.mouse.down()
    page.mouse.move(x + 75, y + 40)
    page.mouse.up()
    page.locator("#ink").click()
    assert any(m["path"] == "paint" and m["data"].get("shape") == "triangle" for m in messages)
    page.keyboard.press("Escape")
    choose("fill", "Füllen")
    page.mouse.click(x - 25, y + 30)
    pixel = "document.querySelector('canvas').getContext('2d').getImageData(5,5,1,1).data[3]"
    page.wait_for_function(pixel + " === 255")
    page.locator("#undo").click()
    page.wait_for_function(pixel + " === 0")
    if width == 390:
        page.locator("#more-tools").click()
        expect(page.locator("#mobile-redo")).to_be_enabled()
        page.locator("#mobile-redo").click()
        assert any(m["path"] == "paint/redo" for m in messages)
    choose("text", "Text")
    page.mouse.click(x, y)
    page.locator("#canvas-text").fill("Grüße")
    page.get_by_role("button", name="Einfügen").click()
    page.wait_for_timeout(100)
    assert any(m["path"] == "paint" and m["data"].get("text") == "Grüße" for m in messages)
    page.locator("#menu").click()
    page.locator("#snapshots-open").click()
    page.locator("#snapshot-save").click()
    expect(page.locator("#manage-status")).to_have_text("Zwischenstand gespeichert.")
    page.locator("#restore-open").click()
    expect(page.locator("#before-image")).to_be_visible()
    page.keyboard.press("Escape")
    page.locator("#fork-open").click()
    expect(page.locator("#fork-name")).to_have_value("Erste Skizze")
    expect(page.locator("#fork-visibility")).to_have_value("0")
    page.keyboard.press("Escape")
    clear = page.locator("#clear")
    clear.click()
    dialog = page.get_by_role("alertdialog")
    expect(dialog).to_be_visible()
    if width == 390:
        assert abs(dialog.bounding_box()["width"] - width) < 1
    page.keyboard.press("Escape")
    expect(clear).to_be_focused()
    assert {"path": "room/color", "data": {"color": "#f2c230"}} in messages
    assert all(message["path"] != "paint/clear" for message in messages)

    clear.click()
    dialog.get_by_role("button", name="Leinwand leeren", exact=True).click()
    expect(dialog).to_be_hidden()
    # The close event runs after the browser has removed the dialog.
    for _ in range(50):
        if any(message["path"] == "paint/clear" for message in messages):
            break
        page.wait_for_timeout(20)
    assert sum(message["path"] == "paint/clear" for message in messages) == 1
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    assert not errors, errors
    page.close()


def check_live(browser, url, web):
    page = browser.new_page(viewport={"width": 390, "height": 844})
    errors = []
    messages = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.route("**/live/main", lambda route: route.fulfill(path=web / "index.html", content_type="text/html"))

    sockets = []
    def stroke(x):
        return {"path":"paint","data":{"type":"pencil","color":"#2e9e4f",
                "positionStart":{"x":x,"y":20},"positionEnd":{"x":x,"y":40}}}

    def connection(socket):
        sockets.append(socket)
        def receive(message):
            messages.append(message)
            if message != "watch-delta":
                return
            for path, data in [
                ("live/title", {"title":"Freies Atelier"}),
                ("live/presence", {"artists":[], "viewers":1, "watchers":1}),
                ("paint/sync", {"version":1}),
                ("paint/part", {"version":1,"frames":[json.dumps(stroke(10))],"done":False}),
            ]:
                socket.send(json.dumps({"path":path, "data":data}))
        socket.on_message(receive)

    page.route_web_socket("**/live/main/socket", connection)
    page.goto(url + "/live/main")
    expect(page.locator("#room-name")).to_have_text("Freies Atelier")
    expect(page.locator("#meta")).to_contain_text("1 schauen live zu")
    expect(page.locator("#toolbar")).to_be_hidden()
    expect(page.locator("#fullscreen")).to_be_visible()
    def alpha(x):
        return f"document.querySelector('canvas').getContext('2d').getImageData({x},50,1,1).data[3]"
    for _ in range(100):
        if "next:1" in messages:
            break
        page.wait_for_timeout(20)
    assert messages == ["watch-delta","next:1"]
    assert page.evaluate(alpha(20)) == 0
    sockets[0].send(json.dumps(stroke(25)))
    sockets[0].send(json.dumps({"path":"paint/part","data":{"version":1,"frames":[],"done":True}}))
    page.wait_for_function(alpha(20) + " > 0 && " + alpha(50) + " > 0")
    sockets[0].close()
    expect(page.locator("#retry-connection")).to_be_visible()
    page.wait_for_timeout(1200)
    assert len(sockets) == 1
    assert page.evaluate(alpha(50)) > 0
    page.locator("#retry-connection").click()
    expect(page.locator("#retry-connection")).to_be_disabled()
    assert page.evaluate(alpha(50)) > 0
    assert not errors, errors
    page.close()


def check_offline(browser, server):
    url = f"http://127.0.0.1:{server.server_port}"
    context = browser.new_context()
    page = context.new_page()
    page.goto(url)
    manifest = context.request.get(url + "/manifest.webmanifest").json()
    assert manifest["scope"] == "/" and manifest["display"] == "standalone"
    for asset in manifest["icons"] + manifest["screenshots"]:
        assert context.request.get(url + asset["src"]).ok, asset["src"]
    assert {icon["sizes"] for icon in manifest["icons"] if icon.get("purpose") == "maskable"} == {"192x192","512x512"}
    page.evaluate("navigator.serviceWorker.ready")
    page.wait_for_function("Boolean(navigator.serviceWorker.controller)")
    page.evaluate("""localStorage.setItem('paint-room-overview',JSON.stringify({until:Date.now()+10000,titles:['Letztes Atelier']}))""")
    # Stop the real origin too. Chromium can give its service worker a separate network context.
    server.shutdown()
    server.server_close()
    context.set_offline(True)
    page.goto(url + "/?source=offline-check")
    expect(page.get_by_role("heading", name="Du bist offline")).to_be_visible()
    expect(page.locator("#last-rooms")).to_contain_text("Letztes Atelier")
    context.close()


if __name__ == "__main__":
    web = Path(__file__).resolve().parents[1] / "web"
    with ThreadingHTTPServer(("127.0.0.1", 0), partial(SimpleHTTPRequestHandler, directory=web)) as server:
        threading.Thread(target=server.serve_forever, daemon=True).start()
        with sync_playwright() as playwright:
            executable = shutil.which("google-chrome") or shutil.which("chromium")
            browser = playwright.chromium.launch(executable_path=executable)
            for width in (390, 1280):
                check_controls(browser, f"http://127.0.0.1:{server.server_port}", width)
                print(f"{width} px OK")
            check_live(browser, f"http://127.0.0.1:{server.server_port}", web)
            check_offline(browser, server)
            browser.close()
        server.shutdown()
