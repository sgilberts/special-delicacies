<?php

/**
 * Copy this file to agent.config.php and fill it in.
 *
 * The secret must be the same value you paste into Deployment Settings →
 * Environments → Agent secret for this host. It is only ever used to sign and
 * verify requests; it is never logged.
 */

return [
    // Shared secret for this environment. Use at least 32 random characters:
    //   php -r "echo bin2hex(random_bytes(32));"
    'secret' => 'replace-with-the-agent-secret',

    // Absolute path to the project checkout on this host. Windows paths use
    // escaped backslashes, or forward slashes work too.
    'project_dir' => 'C:/ServBay/www/special-delicacies',

    // Directories inside the project. Leave as they are for this repository.
    'frontend_dir' => 'frontend',
    'backend_dir' => 'backend',

    // The branch this host deploys, and the repository the agent reads from.
    'branch' => 'main',
    'repository_url' => 'https://github.com/sgilberts/special-delicacies.git',

    // Optional: append one line per executed step. Keep it outside the web root
    // on shared hosting.
    'log_file' => __DIR__.'/agent.log',
];
