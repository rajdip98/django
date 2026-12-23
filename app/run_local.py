"""
Run the billing app on one computer. Bills are kept in a BillingData folder in
your home folder, away from the program, and are backed up at every start.

    python run_local.py             only this computer can open the app
    python run_local.py --network   other devices on the same network can too
"""
import os
import socket
import sqlite3
import sys
import threading
import webbrowser
from contextlib import closing
from datetime import datetime
from pathlib import Path

PORT = 8000
URL = f'http://localhost:{PORT}'
KEEP_BACKUPS = 30


def already_running(port=PORT):
    with closing(socket.socket()) as probe:
        probe.settimeout(1)
        return probe.connect_ex(('127.0.0.1', port)) == 0


def back_up(data_dir):
    database = data_dir / 'db.sqlite3'
    if not database.exists():
        return
    folder = data_dir / 'backups'
    folder.mkdir(exist_ok=True)
    target = folder / f'billing-{datetime.now():%Y-%m-%d-%H%M%S}.sqlite3'
    with closing(sqlite3.connect(database)) as source, closing(sqlite3.connect(target)) as copy:
        source.backup(copy)
    for old in sorted(folder.glob('billing-*.sqlite3'))[:-KEEP_BACKUPS]:
        old.unlink()
    print(f'Backup saved: {target}')


def prepare(collect_static=True):
    """Back up and update the database, then return the app and its data folder."""
    data_dir = Path(os.environ.get('DATA_DIR') or Path.home() / 'BillingData')
    data_dir.mkdir(parents=True, exist_ok=True)
    os.environ['DATA_DIR'] = str(data_dir)
    os.environ['DJANGO_SETTINGS_MODULE'] = 'defang_sample.settings'
    back_up(data_dir)

    import django
    from django.core.management import call_command

    django.setup()
    call_command('migrate', verbosity=0)
    if collect_static:
        call_command('collectstatic', interactive=False, verbosity=0)

    from defang_sample.wsgi import application

    from billing import webhooks

    threading.Thread(target=webhooks.send_forever, daemon=True).start()
    return application, data_dir


def main():
    if already_running():
        print(f'Port {PORT} is already in use, probably by the billing app. Opening {URL}')
        webbrowser.open(URL)
        return

    application, data_dir = prepare()

    from waitress import serve

    network = '--network' in sys.argv[1:]
    print(f'\nBilling is running at {URL}\nYour data is in {data_dir}')
    if network:
        print(f'Other devices on your network: http://{socket.gethostname()}:{PORT}')
    print('Keep this window open while you work. Close it to stop.\n')
    threading.Timer(1.5, webbrowser.open, [URL]).start()
    serve(application, host='0.0.0.0' if network else '127.0.0.1', port=PORT, threads=8)


if __name__ == '__main__':
    main()
