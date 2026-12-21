"""Entry point of the SpheRealm agent. Only needs the Python standard library (3.9 or later)."""
import os
import sys

# Python runs isolated (-I), so the folder of the script is not searched by itself.
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)


def main() -> int:
    command = sys.argv[1] if len(sys.argv) > 1 else ''
    if command == 'run':
        from spherealm.agent import run
        return run()
    if command == 'install':  # install PACKAGE_FOLDER
        from spherealm.service import install
        return install(sys.argv[2])
    if command == 'uninstall':
        from spherealm.service import uninstall
        return uninstall()
    if command == 'notice':  # the window the user of the computer sees
        from spherealm.notice import show
        return show()
    if command == 'screen':  # screen ORDER_FILE: shows and controls the desktop it runs on
        from spherealm.remote.helper import run
        return run(sys.argv[2])
    if command == 'terminal':  # the login of a terminal in the browser
        from spherealm.terminal import login
        return login()
    if command == 'check':  # can this version start with this Python?
        import spherealm.agent  # noqa: F401
        import spherealm.remote.helper  # noqa: F401
        print('ok')
        return 0
    print('Usage: main.py run | install FOLDER | uninstall | notice | screen FILE | terminal | check', file=sys.stderr)
    return 2


if __name__ == '__main__':
    sys.exit(main())
