#!/bin/sh
# Started by the service. Runs the current version, and goes back to the previous one if an
# update does not work (see spherealm/update.py).
cd "$(dirname "$0")" || exit 1
read -r AGENT PYTHON < current || exit 1
"runtimes/$PYTHON/python/bin/python3" -I -B "versions/$AGENT/main.py" run
code=$?
read -r NEXT < current
# If `current` changed meanwhile, this was the old version making place for an update.
if [ -f trying ] && [ -f previous ] && [ "$NEXT" = "$AGENT $PYTHON" ]; then
    mv current failed
    touch failed
    mv previous current
    rm -f trying
fi
exit $code
