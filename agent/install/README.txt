SpheRealm agent

This package contains a key that enrolls computers in the panel. Do not pass it on, and
delete it after the installation.

Linux, macOS:  unpack it, then run in its folder:  sudo sh install.sh
Windows:       unpack it, right click install.cmd, "Run as administrator"

To remove the agent: "sudo sh install.sh uninstall" or "install.cmd uninstall".

macOS, remote control of the screen (the terminal needs none of this): somebody at the Mac has to allow it once. At the first connection macOS
asks for Screen Recording, and for Accessibility (mouse and keyboard). Turn on SpheRealmAgent
in both lists of System Settings, Privacy & Security, then connect again. After an update of Python
macOS asks again. An entry called python3... is from an earlier version and can be removed.

Linux, remote control: an Xorg session needs libXtst (libxtst6). A Wayland session of GNOME or KDE Plasma
needs the PipeWire plugin of GStreamer (gstreamer1.0-pipewire or pipewire-gstreamer), and the user has to
allow it on the screen at the first connection. Without a desktop, or if it cannot be shown, a terminal opens instead.

macOS: the file manager only reaches the folders of the users (Desktop, Documents...) after
Full Disk Access was given to
/Library/SpheRealmAgent/runtimes/.../python/bin/SpheRealmAgent
in System Settings, Privacy & Security.
