<?php

return [
    // Address of the panel for the agents, https. Empty: the address the panel is opened with.
    'url' => env('AGENT_URL'),

    // Certificate (PEM) the agents trust besides the ones of the operating system.
    'ca' => env('AGENT_CA'),

    // What the user of a computer sees while somebody is connected.
    'notice' => env('AGENT_NOTICE', 'This computer is being accessed remotely.'),

    // Python the agents bring with them.
    'python' => env('AGENT_PYTHON', '3.14'),

    // Look for a new Python every day, and update the agents of the computers without asking.
    'update_packages' => env('AGENT_UPDATE_PACKAGES', true),
    'update_clients' => env('AGENT_UPDATE_CLIENTS', true),

    // Days an installer can enroll computers.
    'enrollment_days' => 7,

    // Where the programs are: the agent in the source of the panel, the packages in the storage.
    'source' => base_path('agent'),
    'storage' => env('AGENT_STORAGE', storage_path('app/agents')),

    // The app for phones: its source, and the program that is built from it on this server.
    'android_source' => base_path('android'),
    'android_app' => env('AGENT_ANDROID_APP', storage_path('app/agents/spherealm-agent.apk')),

    // Tools of the build. Empty: java on the PATH, and the SDK and Gradle in storage/app/agents/android.
    'android_java_home' => env('AGENT_ANDROID_JAVA_HOME'),
    'android_sdk' => env('AGENT_ANDROID_SDK'),
    'android_gradle_home' => env('AGENT_ANDROID_GRADLE_HOME'),

    // Releases of https://github.com/astral-sh/python-build-standalone
    'python_releases' => 'https://api.github.com/repos/astral-sh/python-build-standalone/releases/latest',
];
