Feature: List, count and run the jobs in the job queue

  Background:
    Given a wiki
    # Two null jobs, the first of which queues another one when it runs, and a job that fails
    # because the page it would clean up still exists.
    And a file "/tmp/jobs.php" with:
      """
      $services = MediaWiki\MediaWikiServices::getInstance();
      $jobs = $services->getJobFactory();
      $page = $services->getPageStore()->getPageByText('Main Page');
      $group = $services->getJobQueueGroup();
      $group->push($jobs->newJob('null', ['lives' => 2]));
      $group->push($jobs->newJob('null', []));
      $group->push($jobs->newJob('deleteLinks', ['namespace' => 0, 'title' => 'Main_Page', 'pageId' => $page->getId()]));
      """
    # On SQLite, MediaWiki's installer keeps the job queue in a database file of its own, which
    # `mw maint sql` doesn't see, so the jobs are queued through PHP.
    When I run "mw maint eval < /tmp/jobs.php"

  Scenario: Queued jobs are listed and counted
    When I run "mw job list"
    Then STDOUT should be like:
      """
      id	type	title	timestamp
      {id}	deleteLinks	Main Page	{timestamp}
      {id}	null		{timestamp}
      {id}	null		{timestamp}
      """
    When I run "mw job list deleteLinks --field=params"
    Then STDOUT should contain:
      """
      {"pageId":
      """
    When I run "mw job list --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    When I run "mw job count"
    Then STDOUT should be:
      """
      3
      """
    When I run "mw job count null"
    Then STDOUT should be:
      """
      2
      """
    When I try "mw job list nonsense"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown job type 'nonsense'.
      """

  Scenario: Jobs run until the queue is empty, and a failed job fails the command
    When I run "mw job run null --limit=1"
    Then STDOUT should be like:
      """
      Ran the job 'null' in {seconds}s.
      Success: Ran a total of 1 job.
      """
    # One of the null jobs queues another one.
    When I run "mw job run null"
    Then STDOUT should be like:
      """
      Ran the job 'null' in {seconds}s.
      Ran the job 'null' in {seconds}s.
      Success: Ran a total of 2 jobs.
      """
    When I try "mw job run null deleteLinks 2>&1"
    Then the return code should be 1
    And STDOUT should be like:
      """
      Warning: The job 'deleteLinks' failed after {seconds}s: deleteLinks: Page #{id} exists.
      Error: Ran a total of 1 job; 1 job failed.
      """
    When I run "mw job count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw job run"
    Then STDOUT should be:
      """
      Success: Ran a total of 0 jobs.
      """

  Scenario: Jobs don't run while the wiki is read-only
    Given a file "/var/www/html/images/lock_yBgMBwiR" with:
      """
      Upgrade
      """
    When I try "mw job run"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Upgrade.
      """
    When I run "mw job count"
    Then STDOUT should be:
      """
      3
      """
