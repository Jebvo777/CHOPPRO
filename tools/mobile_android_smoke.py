"""Exercise portal selection in a freshly installed Android test application."""

from pathlib import Path
import re
import subprocess
import time
from xml.etree import ElementTree


OUTPUT = Path("dist")
PACKAGE = "ru.choppro.guard"
LOOPBACK_PORTAL = "https://127.0.0.1:9/"
OUTPUT.mkdir(exist_ok=True)


def adb(*arguments):
    return subprocess.check_output(["adb", *arguments], timeout=40).decode(errors="replace")


def ui_nodes():
    adb("shell", "uiautomator", "dump", "/sdcard/choppro-ui.xml")
    return ElementTree.fromstring(adb("exec-out", "cat", "/sdcard/choppro-ui.xml")).iter("node")


def wait(*, text=None, resource=None, timeout=60):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            for node in ui_nodes():
                if text and text not in (node.get("text", ""), node.get("content-desc", "")):
                    continue
                if resource and node.get("resource-id", "").split("/")[-1] != resource:
                    continue
                return node
        except (ElementTree.ParseError, subprocess.SubprocessError):
            pass
        time.sleep(1)
    raise RuntimeError(f"Элемент не появился: {text or resource}")


def tap(resource):
    node = wait(resource=resource)
    bounds = [int(number) for number in re.findall(r"\d+", node.get("bounds", ""))]
    if len(bounds) != 4:
        raise RuntimeError("Нет координат у элемента " + resource)
    left, top, right, bottom = bounds
    adb("shell", "input", "tap", str((left + right) // 2), str((top + bottom) // 2))


def enter_address(value, previous=""):
    tap("server-url")
    if previous:
        adb("shell", "input", "keyevent", "KEYCODE_MOVE_END")
        adb("shell", "input", "keyevent", *(["KEYCODE_DEL"] * len(previous)))
    adb("shell", "input", "text", value)
    keyboard = adb("shell", "dumpsys", "input_method")
    if "mInputShown=true" in keyboard or "mIsInputViewShown=true" in keyboard:
        adb("shell", "input", "keyevent", "KEYCODE_BACK")
    tap("portal-confirm")


def screenshot(filename):
    data = subprocess.check_output(["adb", "exec-out", "screencap", "-p"], timeout=30)
    (OUTPUT / filename).write_bytes(data)


def check_login():
    wait(text="Вход сотрудника")
    portal = wait(resource="current-portal")
    assert LOOPBACK_PORTAL in (portal.get("text", "") + portal.get("content-desc", ""))
    wait(resource="phone")
    assert wait(resource="login-submit").get("enabled") == "false"


def main():
    wait(text="Подключить портал")
    address = wait(resource="server-url")
    value = address.get("text", "")
    hint = address.get("hint", "")
    assert value in ("", hint, "https://"), "Адрес предзаполнен"
    assert wait(resource="portal-confirm").get("enabled") == "false"
    screenshot("CHOPPRO_Android_portal.png")

    insecure = "http://127.0.0.1:9/"
    enter_address(insecure)
    wait(text="Укажите адрес с HTTPS")
    enter_address(LOOPBACK_PORTAL, previous=insecure)
    check_login()
    screenshot("CHOPPRO_Android_login.png")

    adb("shell", "am", "force-stop", PACKAGE)
    adb("shell", "am", "start", "-W", "-n", PACKAGE + "/.MainActivity")
    check_login()
    tap("change-portal")
    wait(text="Подключить портал")
    print("PASS Android: выбор HTTPS-портала, локальная проверка адреса, экран входа и восстановление выбора")


if __name__ == "__main__":
    try:
        main()
    except Exception:
        screenshot("CHOPPRO_Android_failure.png")
        raise
