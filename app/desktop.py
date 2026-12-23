"""
Run billing as a desktop program. It opens in its own window, using the Edge or
Chrome already on the computer, and stops when that window is closed.

The Mac app has a window of its own and only needs the server: it runs this with
--serve, reads the port from the first line, and closes our input to stop it.
"""
import os
import shutil
import subprocess
import sys
import threading
import time
import traceback
import urllib.error
import urllib.request
import webbrowser
from datetime import datetime
from pathlib import Path

import run_local

WINDOWS = sys.platform == 'win32'
PORTS = range(run_local.PORT, run_local.PORT + 10)


def show_message(text):
    if WINDOWS:
        import ctypes
        ctypes.windll.user32.MessageBoxW(None, text, 'Billing', 0x40040)
    else:
        print(text)


def is_billing(port):
    try:
        with urllib.request.urlopen(f'http://127.0.0.1:{port}/sw.js', timeout=5) as answer:
            return b'billing' in answer.read().lower()
    except (OSError, ValueError):
        return False


def choose_port():
    """Return a port, and whether billing already runs there."""
    for port in PORTS:
        if not run_local.already_running(port):
            return port, False
        if is_billing(port):
            return port, True
    raise RuntimeError(f'Ports {PORTS[0]} to {PORTS[-1]} are all used by other programs.')


def find_browser():
    if os.environ.get('BILLING_BROWSER'):
        return os.environ['BILLING_BROWSER']
    if WINDOWS:
        for program in (r'Microsoft\Edge\Application\msedge.exe',
                        r'Google\Chrome\Application\chrome.exe'):
            for name in ('ProgramFiles(x86)', 'ProgramFiles', 'LOCALAPPDATA'):
                path = Path(os.environ.get(name, 'C:\\')) / program
                if path.is_file():
                    return str(path)
        return None
    names = ('chromium', 'chromium-browser', 'google-chrome', 'microsoft-edge')
    return next(filter(None, map(shutil.which, names)), None)


class Window:
    """
    The billing window. The process we start is not always the one that shows it:
    a browser already running with this profile, even in the background, takes
    over and ours ends at once. So also look at the profile's lock file, which
    exists for as long as any browser uses the profile.
    """
    HAND_OVER_SECONDS = 15

    def __init__(self, browser, url):
        base = Path(os.environ.get('LOCALAPPDATA') or Path.home() / '.cache')
        self.profile = base / 'Billing' / 'window'
        self.started = time.monotonic()
        self.process = subprocess.Popen([
            browser, f'--app={url}', f'--user-data-dir={self.profile}',
            '--no-first-run', '--no-default-browser-check', '--disable-background-mode',
            *os.environ.get('BILLING_BROWSER_ARGS', '').split()])

    def is_open(self):
        return (self.process.poll() is None
                or os.path.lexists(self.profile / ('lockfile' if WINDOWS else 'SingletonLock'))
                or time.monotonic() - self.started < self.HAND_OVER_SECONDS)


def start_server(port):
    static = Path(__file__).parent / 'staticfiles'
    application, _ = run_local.prepare(collect_static=not static.is_dir())

    from waitress import create_server

    server = create_server(application, host='127.0.0.1', port=port, threads=8)
    threading.Thread(target=server.run, daemon=True).start()
    print(f'{datetime.now():%Y-%m-%d %H:%M:%S} Billing started on port {port}')


def main():
    port, running = choose_port()
    if not running:
        start_server(port)

    url = f'http://127.0.0.1:{port}/'
    browser = find_browser()
    if browser is None:
        webbrowser.open(url)
        show_message('Billing is open in your web browser.\n\n'
                     'Keep this message open while you work. Press OK to stop billing.')
        return

    window = Window(browser, url)
    while window.is_open():
        time.sleep(1)
        # The copy that was already running may stop first, so take over from it.
        if running and not run_local.already_running(port):
            start_server(port)
            running = False
    print(f'{datetime.now():%Y-%m-%d %H:%M:%S} Window closed')


def serve_for_app(answer):
    import select

    port, running = choose_port()
    if not running:
        start_server(port)
    print(port, file=answer, flush=True)
    while not (select.select([sys.stdin], [], [], 1)[0] and not sys.stdin.buffer.read1()):
        # The copy that was already running may stop first, so take over from it.
        if running and not run_local.already_running(port):
            start_server(port)
            running = False
    print(f'{datetime.now():%Y-%m-%d %H:%M:%S} Billing stopped')


if __name__ == '__main__':
    serving = '--serve' in sys.argv[1:]
    data_dir = Path(os.environ.get('DATA_DIR') or Path.home() / 'BillingData')
    log_path = data_dir / 'billing.log'
    try:
        data_dir.mkdir(parents=True, exist_ok=True)
        terminal = sys.stdout
        if serving or sys.stderr is None:  # started without a console
            too_big = log_path.exists() and log_path.stat().st_size > 1_000_000
            sys.stdout = sys.stderr = open(
                log_path, 'w' if too_big else 'a', encoding='utf-8', buffering=1)
        serve_for_app(terminal) if serving else main()
    except Exception as error:
        traceback.print_exc()
        show_message(f'Billing could not start.\n\n{error}\n\nDetails are in {log_path}')
        sys.exit(1)
