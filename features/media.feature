Feature: Import files into the wiki

  Background:
    Given a wiki
    # Two different one-pixel PNG images.
    And a file "/tmp/red.b64" with:
      """
      iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==
      """
    And a file "/tmp/clear.b64" with:
      """
      iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=
      """
    When I run "mkdir -p /tmp/media && base64 -d /tmp/red.b64 > /tmp/media/red.png && base64 -d /tmp/clear.b64 > /tmp/media/clear.png"

  Scenario: Files are uploaded with a description page and an upload log entry
    When I run "mw --user=Admin media import /tmp/media/red.png /tmp/media/clear.png --summary=Pixels --desc='[[Category:Pixels]]'"
    Then STDOUT should be:
      """
      Imported file '/tmp/media/red.png' as 'File:Red.png'.
      Imported file '/tmp/media/clear.png' as 'File:Clear.png'.
      Success: Imported 2 of 2 files.
      """
    # The upload took a copy, so the original is still there.
    When I run "test -f /tmp/media/red.png"
    When I run "mw page get File:Red.png"
    Then STDOUT should be:
      """
      [[Category:Pixels]]
      """
    When I run "mw log list --type=upload --fields=action,title,user,comment"
    Then STDOUT should be:
      """
      action	title	user	comment
      upload	File:Clear.png	Admin	Pixels
      upload	File:Red.png	Admin	Pixels
      """
    When I run "mw media import /tmp/media/red.png --title=Dot.png --summary='A dot' --porcelain"
    Then STDOUT should be like:
      """
      {id}
      """
    # Without --desc, the summary is the description.
    When I run "mw page get File:Dot.png"
    Then STDOUT should be:
      """
      A dot
      """
    # A path that is a number works like any other.
    When I run "cd /tmp/media && cp clear.png 123 && mw --path=/var/www/html media import 123 --title=Number.png"
    Then STDOUT should contain:
      """
      Imported file '123' as 'File:Number.png'.
      """

  Scenario: An existing file needs --overwrite, and --skip-duplicates skips known content
    When I run "mw media import /tmp/media/red.png --title=Pixel.png"
    And I try "mw media import /tmp/media/clear.png --title=Pixel.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file '/tmp/media/clear.png'. Reason: 'File:Pixel.png' already exists. Pass --overwrite to upload a new version.
      Error: No files imported (1 failed).
      """
    # MediaWiki names the archived version after the second, so a new version in the same second
    # as the old one fails.
    When I run "sleep 1; mw media import /tmp/media/clear.png --title=Pixel.png --overwrite"
    Then STDOUT should contain:
      """
      Imported file '/tmp/media/clear.png' as 'File:Pixel.png'.
      """
    When I run "mw log list --type=upload --fields=action,title"
    Then STDOUT should be:
      """
      action	title
      overwrite	File:Pixel.png
      upload	File:Pixel.png
      """
    # The same content under its own name is skipped even with --overwrite, under another name
    # only with --skip-duplicates.
    When I run "mw media import /tmp/media/clear.png --title=Pixel.png --overwrite"
    Then STDOUT should be:
      """
      Skipped importing file '/tmp/media/clear.png'. Reason: 'File:Pixel.png' already has this content.
      Success: Imported 0 of 1 file (1 skipped).
      """
    When I run "mw media import /tmp/media/clear.png --skip-duplicates"
    Then STDOUT should be:
      """
      Skipped importing file '/tmp/media/clear.png'. Reason: Its content already exists as 'File:Pixel.png'.
      Success: Imported 0 of 1 file (1 skipped).
      """
    When I run "mw media import /tmp/media/clear.png"
    Then STDOUT should contain:
      """
      Imported file '/tmp/media/clear.png' as 'File:Clear.png'.
      """

  Scenario: Every file is checked before the first upload
    Given a file "/tmp/media/text.png" with:
      """
      Not an image
      """
    When I run "touch /tmp/media/empty.png && echo x > /tmp/media/notes.txt"
    And I try "mw media import /tmp/media/red.png /tmp/media/text.png /tmp/media/empty.png /tmp/media/notes.txt /tmp/media/missing.png /tmp/media 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file '/tmp/media/text.png'. Reason: File extension ".png" does not match the detected MIME type of the file (text/plain).
      Warning: Unable to import file '/tmp/media/empty.png'. Reason: The file is empty.
      Warning: Unable to import file '/tmp/media/notes.txt'. Reason: Files of type 'txt' aren't allowed. Use one of: png, gif, jpg, jpeg, webp.
      Warning: Unable to import file '/tmp/media/missing.png'. Reason: File doesn't exist.
      Warning: Unable to import file '/tmp/media'. Reason: It isn't a file.
      Error: No files imported (5 failed).
      """
    When I run "mw log list --type=upload --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I try "mw media import /tmp/media/red.png --title=.png"
    Then STDERR should contain:
      """
      Reason: '.png' needs a name before its extension.
      """
    When I try "MW_CLI_TEST_TMP_DIRECTORY=/nonexistent mw media import /tmp/media/red.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file '/tmp/media/red.png'. Reason: Can't create a temporary file.
      Error: No files imported (1 failed).
      """
    When I try "mw media import /tmp/media/red.png /tmp/media/clear.png --title=Both.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Error: --title works only with a single file.
      """

  Scenario: Files of one import must not share a name, and their duplicates can be skipped
    When I run "mkdir -p /tmp/other && cp /tmp/media/clear.png /tmp/other/red.png && cp /tmp/media/red.png /tmp/media/copy.png"
    And I try "mw media import /tmp/media/red.png /tmp/other/red.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file '/tmp/other/red.png'. Reason: '/tmp/media/red.png' in this import is also uploaded as 'File:Red.png'.
      Error: No files imported (1 failed).
      """
    # copy.png is skipped as a copy of red.png, although a different File:Copy.png exists.
    When I run "mw media import /tmp/media/clear.png --title=Copy.png"
    And I run "mw media import /tmp/media/red.png /tmp/media/copy.png --skip-duplicates"
    Then STDOUT should be:
      """
      Imported file '/tmp/media/red.png' as 'File:Red.png'.
      Skipped importing file '/tmp/media/copy.png'. Reason: It has the same content as '/tmp/media/red.png' in this import.
      Success: Imported 1 of 2 files (1 skipped).
      """

  Scenario: A refused upload is reported, and nothing is uploaded to a read-only wiki
    # An extension refuses during the upload, after the checks passed.
    When I try "MW_CLI_TEST_REFUSE_UPLOAD=1 mw media import /tmp/media/red.png /tmp/media/clear.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file '/tmp/media/red.png'. Reason: You are not allowed to execute the action you have requested.
      Warning: Unable to import file '/tmp/media/clear.png'. Reason: You are not allowed to execute the action you have requested.
      Error: No files imported (2 failed).
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw media import /tmp/media/red.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Error: The wiki is read-only: Maintenance.
      """

  Scenario: A file that changes, or whose wiki file appears, after the checks isn't uploaded
    When I run "cp /tmp/media/clear.png /tmp/media/late.png"
    And I try "MW_CLI_TEST_CHANGE_AFTER_UPLOAD=/tmp/media/late.png mw media import /tmp/media/red.png /tmp/media/late.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Imported file '/tmp/media/red.png' as 'File:Red.png'.
      Warning: Unable to import file '/tmp/media/late.png'. Reason: The file changed after it was checked.
      Error: Only imported 1 of 2 files (1 failed).
      """
    When I run "cp /tmp/media/red.png /tmp/media/dot.png"
    And I try "MW_CLI_TEST_UPLOAD_AFTER_UPLOAD=Clear.png=/tmp/media/red.png mw media import /tmp/media/dot.png /tmp/media/clear.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Imported file '/tmp/media/dot.png' as 'File:Dot.png'.
      Warning: Unable to import file '/tmp/media/clear.png'. Reason: Its wiki file was uploaded meanwhile.
      Error: Only imported 1 of 2 files (1 failed).
      """

  Scenario: A file comes from stdin or from a URL
    When I run "cat /tmp/media/red.png | mw media import - --title=Stdin.png"
    Then STDOUT should be:
      """
      Imported file '-' as 'File:Stdin.png'.
      Success: Imported 1 of 1 file.
      """
    When I try "mw media import - 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Error: A file from stdin (-) needs --title.
      """
    # The test wiki's web server serves the file.
    When I run "cp /tmp/media/clear.png /var/www/html/images/served.png && mw media import http://localhost/images/served.png"
    Then STDOUT should be:
      """
      Imported file 'http://localhost/images/served.png' as 'File:Served.png'.
      Success: Imported 1 of 1 file.
      """
    # The wiki answers unknown paths itself, so a script stands in for a missing file.
    Given a file "/var/www/html/scenario/missing.php" with:
      """
      <?php http_response_code(404); echo 'Not found';
      """
    When I try "mw media import http://localhost/scenario/missing.php --title=Missing.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file 'http://localhost/scenario/missing.php'. Reason: Can't download it: There was a problem during the HTTP request: 404 Not Found.
      Error: No files imported (1 failed).
      """
    # A chain of redirects with each kind of Location (relative, scheme-relative, absolute,
    # query only and host-relative), each with a body that must not end up in the download.
    Given a file "/var/www/html/scenario/moved.php" with:
      """
      <?php
      $next = ['moved.php?s=1', '//localhost/scenario/moved.php?s=2', 'HTTP://localhost/scenario/moved.php?s=3', '?s=4', '/images/served.png'];
      header('Location: ' . $next[(int) ($_GET['s'] ?? 0)], true, 302);
      echo 'Moved';
      """
    When I run "mw media import http://localhost/scenario/moved.php --title=Redirected.png --skip-duplicates"
    Then STDOUT should be:
      """
      Skipped importing file 'http://localhost/scenario/moved.php'. Reason: Its content already exists as 'File:Served.png'.
      Success: Imported 0 of 1 file (1 skipped).
      """
    Given a file "/var/www/html/scenario/loop.php" with:
      """
      <?php header('Location: loop.php', true, 302);
      """
    When I try "mw media import http://localhost/scenario/loop.php --title=Loop.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file 'http://localhost/scenario/loop.php'. Reason: Can't download it: it redirects too often, or nowhere.
      Error: No files imported (1 failed).
      """
    When I try "mw media import http://localhost/images/served.png/ 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file 'http://localhost/images/served.png/'. Reason: Pass --title with a file name.
      Error: No files imported (1 failed).
      """
    When I try "mw media import - /tmp/media/red.png --title=Both.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Error: A file from stdin (-) can only be imported alone.
      """
    # A password doesn't belong in the command line, nor in the output.
    When I try "mw media import http://someone:secret@localhost/images/served.png --title=Login.png 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Warning: Unable to import file 'http://localhost/images/served.png'. Reason: A URL can't hold a user or password. Download the file and pipe it in with -.
      Error: No files imported (1 failed).
      """
    # Neither a download nor stdin may be larger than an upload may be.
    When I try "MW_CLI_TEST_MAX_UPLOAD=10 mw media import http://localhost/images/served.png --title=Big.png 2>&1"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Reason: The file is larger than 10 bytes.
      """
    When I try "cat /tmp/media/red.png | MW_CLI_TEST_MAX_UPLOAD=10 mw media import - --title=Big.png 2>&1"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Reason: The file is larger than 10 bytes.
      """

  @ssh
  Scenario: A local file reaches a remote wiki through stdin
    When I run "cd /tmp && cat /tmp/media/red.png | mw --ssh=root@localhost/var/www/html media import - --title=Remote.png"
    Then STDOUT should be:
      """
      Imported file '-' as 'File:Remote.png'.
      Success: Imported 1 of 1 file.
      """
