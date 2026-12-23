"""
Run billing as a desktop program. It opens in its own window, using the Edge or
Chrome already on the computer, and stops when that window is closed.
"""
import os
import shutil
import subprocess
import sys
import threading
import traceback
import urllib.error
import urllib.request
import webbrowser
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


def open_window(port):
    """Show the app and wait until its window is closed."""
    url = f'http://localhost:{port}/'
    browser = find_browser()
    if browser is None:
        webbrowser.open(url)
        show_message('Billing is open in your web browser.\n\n'
                     'Keep this message open while you work. Press OK to stop billing.')
        return
    # Its own profile keeps this window apart from normal browsing, so the
    # process ends when the billing window closes.
    base = Path(os.environ.get('LOCALAPPDATA') or Path.home() / '.cache')
    subprocess.run([
        browser, f'--app={url}', f'--user-data-dir={base / "Billing" / "window"}',
        '--no-first-run', '--no-default-browser-check', '--disable-background-mode',
        *os.environ.get('BILLING_BROWSER_ARGS', '').split()], check=False)


def main():
    port, running = choose_port()
    if running:
        open_window(port)
        return

    application, _ = run_local.prepare(collect_static=not (Path(__file__).parent / 'staticfiles').is_dir())

    from waitress import create_server

    server = create_server(application, host='127.0.0.1', port=port, threads=8)
    threading.Thread(target=server.run, daemon=True).start()
    open_window(port)


if __name__ == '__main__':
    data_dir = Path(os.environ.get('DATA_DIR') or Path.home() / 'BillingData')
    log_path = data_dir / 'billing.log'
    try:
        data_dir.mkdir(parents=True, exist_ok=True)
        if sys.stderr is None:  # started without a console
            sys.stdout = sys.stderr = open(log_path, 'w', encoding='utf-8', buffering=1)
        main()
    except Exception as error:
        traceback.print_exc()
        show_message(f'Billing could not start.\n\n{error}\n\nDetails are in {log_path}')
        sys.exit(1)
