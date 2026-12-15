Feature: Read, edit and manage pages

  Scenario: Get, create and update page text
    Given a wiki
    And a file "/tmp/foo.wiki" with:
      """
      Hello [[world]]
      """
    When I run "mw page get Main_Page"
    Then STDOUT should contain:
      """
      MediaWiki has been installed.
      """
    When I run "mw page create Foo /tmp/foo.wiki --summary='First version'"
    Then STDOUT should be like:
      """
      Success: Created page 'Foo' (revision {id}).
      """
    When I run "mw page get Foo"
    Then STDOUT should be:
      """
      Hello [[world]]
      """
    When I run "echo Porcelain | mw page create Bar - --porcelain"
    Then STDOUT should be like:
      """
      {id}
      """
    When I run "mw page update Foo /tmp/foo.wiki"
    Then STDERR should contain:
      """
      Warning: No change: page 'Foo' already has this text.
      """
    When I run "echo 'Second version' | mw page update Foo - --minor"
    Then STDOUT should be like:
      """
      Success: Updated page 'Foo' (revision {id}).
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT actor_name, rev_minor_edit, comment_text FROM revision
      JOIN actor ON rev_actor = actor_id JOIN comment ON rev_comment_id = comment_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 0 AND page_title = 'Foo' ORDER BY rev_id;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should contain:
      """
          [actor_name] => Maintenance script
          [rev_minor_edit] => 0
          [comment_text] => First version
      )
      stdClass Object
      (
          [actor_name] => Maintenance script
          [rev_minor_edit] => 1
      """

  Scenario: Create and update check their input before saving
    When I try "mw page get Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'Nope' doesn't exist.
      """
    When I try "mw page get Special:Version"
    Then STDERR should contain:
      """
      Error: Invalid title 'Special:Version'.
      """
    When I try "mw page create Foo /tmp/nope.wiki"
    Then STDERR should contain:
      """
      Error: Can't read '/tmp/nope.wiki'.
      """
    When I try "mw page update Main_Page /tmp"
    Then STDERR should contain:
      """
      Error: Can't read '/tmp'.
      """
    When I try "script -qec 'mw page update Main_Page' /dev/null"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Error: The text is read from stdin. Pipe it in, or name a file.
      """
    When I try "echo x | mw page create Main_Page"
    Then STDERR should contain:
      """
      Error: Page 'Main Page' already exists.
      """
    When I try "echo x | mw page update Foo"
    Then STDERR should contain:
      """
      Error: Page 'Foo' doesn't exist.
      """
    When I try "echo '{' | mw page create MediaWiki:Foo.json"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error:
      """
    When I try "mw page list --namespace=0 --format=count"
    Then STDOUT should be:
      """
      1
      """

  Scenario: Edits are made as the user from --user
    When I run "echo One | mw --user=Admin page create Foo"
    Given a file "/tmp/q.sql" with:
      """
      SELECT comment_text FROM revision
      JOIN comment ON rev_comment_id = comment_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 0 AND page_title = 'Foo' ORDER BY rev_id LIMIT 1;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should contain:
      """
          [comment_text] => Created page with "One
      """
    When I run "echo Two | mw --user=1 page update Foo"
    And I run "echo Three | mw --quiet page update Foo --summary=Quiet"
    Then STDOUT should be:
      """
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT actor_user FROM revision
      JOIN actor ON rev_actor = actor_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 0 AND page_title = 'Foo' ORDER BY rev_id;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should be like:
      """
      stdClass Object
      (
          [actor_user] => {id}
      )
      stdClass Object
      (
          [actor_user] => 1
      )
      stdClass Object
      (
          [actor_user] => {id}
      )
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT actor_name FROM revision
      JOIN actor ON rev_actor = actor_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 0 AND page_title = 'Foo' ORDER BY rev_id LIMIT 1;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should contain:
      """
          [actor_name] => Admin
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT actor_name FROM revision
      JOIN actor ON rev_actor = actor_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 0 AND page_title = 'Foo' ORDER BY rev_id DESC LIMIT 1;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should contain:
      """
          [actor_name] => Maintenance script
      """
    When I try "echo x | mw --user=Nobody page update Foo"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid user 'Nobody'.
      """
    When I try "echo x | mw --user=999 page update Foo"
    Then STDERR should contain:
      """
      Error: Invalid user '999'.
      """
    When I try "mw --user=Nobody page list --limit=1"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid user 'Nobody'.
      """

  Scenario: List pages by namespace and prefix
    When I run "echo a | mw page create Foo && echo b | mw page create Foo/Bar && echo c | mw page create Help:Foo"
    And I run "mw page list --namespace=0 --fields=title,namespace,redirect --format=csv"
    Then STDOUT should be:
      """
      title,namespace,redirect
      Foo,0,false
      Foo/Bar,0,false
      "Main Page",0,false
      """
    When I run "mw page list --namespace=Help --fields=title,namespace --format=csv"
    Then STDOUT should be:
      """
      title,namespace
      Help:Foo,12
      """
    When I run "mw page list --prefix=foo --field=title"
    Then STDOUT should be:
      """
      Foo
      Foo/Bar
      Help:Foo
      """
    When I run "mw page list --namespace='Help talk' --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw page list --namespace=Help --format=ids"
    Then STDOUT should be like:
      """
      {id}
      """
    When I run "mw page list --namespace=0 --prefix=Foo/ --field=title"
    Then STDOUT should be:
      """
      Foo/Bar
      """
    When I try "mw page list --namespace=Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown namespace 'Nope'.
      """
    When I try "mw page list --namespace="
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown namespace ''.
      """

  Scenario: List more pages than one batch holds
    # Pages 1000 to 1500 in the Main and Talk namespaces, without revisions. The command reads
    # 500 rows per query.
    Given a file "/tmp/pages.sql" with:
      """
      INSERT INTO /*_*/page (page_namespace, page_title, page_is_redirect, page_is_new, page_random, page_touched, page_latest, page_len)
      SELECT 0, CAST(i AS CHAR), 0, 0, 0.5, '20260101000000', 0, 0
      FROM (WITH RECURSIVE n(i) AS (SELECT 1000 UNION ALL SELECT i + 1 FROM n WHERE i < 1500) SELECT i FROM n) AS numbers;
      INSERT INTO /*_*/page (page_namespace, page_title, page_is_redirect, page_is_new, page_random, page_touched, page_latest, page_len)
      SELECT 1, page_title, 0, 0, 0.5, '20260101000000', 0, 0 FROM /*_*/page WHERE page_namespace = 0 AND page_title LIKE '1%';
      """
    When I run "mw maint sql /tmp/pages.sql"
    # Every page once, in order, across the namespaces.
    And I run "mw page list --prefix=1 --fields=namespace,title > /tmp/asc && tail -n +2 /tmp/asc | LC_ALL=C sort -cu && wc -l < /tmp/asc"
    Then STDOUT should be:
      """
      1003
      """
    When I run "mw page list --prefix=1 --order=desc --fields=namespace,title > /tmp/desc && tail -n +2 /tmp/desc | LC_ALL=C sort -rcu && wc -l < /tmp/desc"
    Then STDOUT should be:
      """
      1003
      """
    # The pages have the same length, so the ID decides.
    When I run "mw page list --prefix=1 --orderby=length --fields=length,id > /tmp/length && tail -n +2 /tmp/length | sort -cnu -k2,2 && wc -l < /tmp/length"
    Then STDOUT should be:
      """
      1003
      """
    When I run "mw page list --prefix=1 --order=desc --limit=600 --fields=namespace,title > /tmp/limit && tail -n +2 /tmp/limit | LC_ALL=C sort -rcu && wc -l < /tmp/limit"
    Then STDOUT should be:
      """
      601
      """
    When I run "mw page list --prefix=1 --limit=600 --format=count"
    Then STDOUT should be:
      """
      600
      """

  Scenario: Count pages with an unknown field
    When I try "mw page list --format=count --fields=bogus"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid field: bogus.
      """

  Scenario: List pages in a category
    When I run "echo '[[Category:Fruit]]' | mw page create Apple && echo '[[Category:Fruit]]' | mw page create Banana"
    And I run "echo '[[Category:Fruit]]' | mw page create Category:Citrus && echo '[[Category:Fruit]]' | mw page create Help:Apple"
    And I run "echo '[[Category:Help:Guides]]' | mw page create Help:Peeling"
    And I run "mw page list --category=Fruit"
    Then STDOUT should be like:
      """
      id	title
      {id}	Apple
      {id}	Banana
      {id}	Help:Apple
      {id}	Category:Citrus
      """
    When I run "mw page list --category=:category:fruit --namespace=Category --field=title"
    Then STDOUT should be:
      """
      Category:Citrus
      """
    When I run "mw page list --category=Category:Fruit --prefix=b --field=title"
    Then STDOUT should be:
      """
      Banana
      """
    When I run "mw page list --category=Fruit --limit=2 --field=title"
    Then STDOUT should be:
      """
      Apple
      Banana
      """
    When I run "mw page list --category=Help:Guides --field=title"
    Then STDOUT should be:
      """
      Help:Peeling
      """
    When I run "mw page list --category=Nothing --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw page list --namespace=0 --limit=1 --field=title"
    Then STDOUT should be:
      """
      Apple
      """
    When I try "mw page list --category='<'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid category '<'.
      """
    When I try "mw page list --category=Category:"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid category 'Category:'.
      """

  Scenario: Delete asks for confirmation
    When I run "echo a | mw page create Foo"
    And I try "mw page delete Foo"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No answer on stdin. Pass --yes to run without confirmation.
      """
    When I run "echo n | mw page delete Foo Main_Page"
    Then STDERR should contain:
      """
      Delete 2 pages? [y/n]
      """
    When I run "echo y | mw page delete Foo --reason=Cleanup"
    Then STDOUT should be:
      """
      Success: Deleted page 'Foo'.
      """
    When I try "mw page get Foo"
    Then the return code should be 1

  Scenario: Delete checks all pages before deleting any
    When I try "mw page delete Main_Page Nope Nope2 --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Pages 'Nope', 'Nope2' don't exist.
      """
    When I run "mw page delete Main_Page main_Page --yes"
    Then STDOUT should be:
      """
      Success: Deleted page 'Main Page'.
      """

  Scenario: Move a page with or without a redirect
    When I run "echo text | mw page create Foo"
    And I run "mw page move Foo Bar --reason=Rename"
    Then STDOUT should be:
      """
      Success: Moved page 'Foo' to 'Bar'.
      """
    When I run "mw page get Foo"
    Then STDOUT should be:
      """
      #REDIRECT [[Bar]]
      """
    When I run "mw page move Bar Help:Bar --no-redirect"
    And I try "mw page get Bar"
    Then the return code should be 1
    When I try "mw page move Help:Bar Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error:
      """
    When I run "mw page get Help:Bar"
    Then STDOUT should be:
      """
      text
      """

  Scenario: Protect a page
    When I run "mw page protect Main_Page --edit=sysop --reason=Busy"
    Then STDOUT should be:
      """
      Success: Protected page 'Main Page': edit=sysop, move=all.
      """
    When I run "mw page protect Main_Page --move=autoconfirmed --expiry='1 week'"
    Then STDOUT should be:
      """
      Success: Protected page 'Main Page': edit=sysop, move=autoconfirmed.
      """
    When I run "mw page protect Main_Page --edit=all"
    Then STDOUT should be:
      """
      Success: Protected page 'Main Page': edit=all, move=autoconfirmed.
      """
    When I run "mw maint sql --query='SELECT pr_type, pr_level, pr_expiry IS NULL AS forever FROM page_restrictions'"
    Then STDOUT should contain:
      """
          [pr_type] => move
          [pr_level] => autoconfirmed
          [forever] => 0
      """

  Scenario: Protect checks its options
    When I try "mw page protect Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Pass --edit or --move.
      """
    When I try "mw page protect Main_Page --edit=nope"
    Then STDERR should contain:
      """
      Error: Invalid --edit level 'nope'. Use all, autoconfirmed, sysop.
      """
    When I try "mw page protect Main_Page --edit=sysop --expiry=yesterday"
    Then STDERR should contain:
      """
      Error: Invalid expiry 'yesterday'. Use a future time like '1 week' or 'infinite'.
      """
    When I try "mw page protect Nope --edit=sysop"
    Then STDERR should contain:
      """
      Error: Page 'Nope' doesn't exist.
      """

  Scenario: Purge pages
    When I run "mw page purge Main_Page"
    Then STDOUT should be:
      """
      Success: Purged page 'Main Page'.
      """

  @ssh
  Scenario: An SSH alias's user edits on the remote wiki
    Given a file "/tmp/project/mw.ini" with:
      """
      [@prod]
      ssh = root@localhost
      path = /var/www/html
      user = Admin
      """
    When I run "cd /tmp/project && echo text | mw @prod page create Foo"
    Then STDOUT should be like:
      """
      Success: Created page 'Foo' (revision {id}).
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT actor_name FROM revision
      JOIN actor ON rev_actor = actor_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 0 AND page_title = 'Foo' ORDER BY rev_id;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should contain:
      """
          [actor_name] => Admin
      """

  Scenario: Pages are listed by the user who created them
    When I run "mw user create Spammer"
    And I run "echo a | mw --user=Spammer page create 'Spam one' && echo b | mw --user=Spammer page create Help:Spam"
    And I run "echo c | mw page create Clean && echo d | mw --user=Spammer page update Clean"
    And I run "mw page list --author=spammer --field=title"
    Then STDOUT should be:
      """
      Spam one
      Help:Spam
      """
    When I run "mw page list --author=$(mw user get Spammer --field=id) --namespace=Help --field=title"
    Then STDOUT should be:
      """
      Help:Spam
      """
    When I run "mw page list --author=Nobody --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I try "mw page list --author="
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --author needs a value.
      """
    # A first revision that hides its user doesn't count.
    Given a file "/tmp/hide.sql" with:
      """
      UPDATE revision SET rev_deleted = 4 WHERE rev_page = (SELECT page_id FROM page WHERE page_namespace = 12 AND page_title = 'Spam');
      """
    When I run "mw maint sql /tmp/hide.sql"
    And I run "mw page list --author=Spammer --field=title"
    Then STDOUT should be:
      """
      Spam one
      """

  Scenario: Pages are filtered by redirect and size, and sorted
    When I run "echo '#REDIRECT [[Main Page]]' | mw page create Home && echo abc | mw page create Short"
    And I run "mw page list --redirect --namespace=0 --field=title"
    Then STDOUT should be:
      """
      Home
      """
    When I run "mw page list --no-redirect --namespace=0 --orderby=length --order=desc --fields=title,length --format=csv"
    Then STDOUT should be like:
      """
      title,length
      "Main Page",{id}
      Short,3
      """
    When I run "mw page list --min-size=3 --max-size=23 --namespace=0 --orderby=title --order=desc --field=title"
    Then STDOUT should be:
      """
      Short
      Home
      """
    When I run "mw page list --prefix=Short --fields=redirect,length,model --format=json"
    Then STDOUT should be:
      """
      [{"redirect":false,"length":3,"model":"wikitext"}]
      """
    When I run "mw page list --prefix=Short --fields=touched,latest --format=csv"
    Then STDOUT should be like:
      """
      touched,latest
      "{timestamp}",{id}
      """
    When I try "mw page list --orderby=date"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid orderby 'date'. Use one of: title, id, length, touched.
      """
    When I try "mw page list --order=up"
    Then STDERR should contain:
      """
      Error: Invalid order 'up'. Use one of: asc, desc.
      """
    When I try "mw page list --min-size=-1"
    Then STDERR should contain:
      """
      Error: --min-size must be a number of bytes.
      """

  Scenario: Deleted pages are restored with their revisions
    When I run "echo a | mw page create Foo && echo b | mw page update Foo && mw page delete Foo --yes"
    And I try "mw page undelete Foo Bar --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'Bar' has no deleted revisions.
      """
    # $wgReadOnlyFile's default location; a file there makes the wiki read-only.
    Given a file "/var/www/html/images/lock_yBgMBwiR" with:
      """
      Upgrade
      """
    # The scenario goes on, so the lock file goes in the same step; reset-wiki only runs between
    # scenarios.
    When I try "mw page undelete Foo --yes; rc=$?; rm /var/www/html/images/lock_yBgMBwiR; exit $rc"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Upgrade.
      """
    When I run "echo x | mw page create Baz && mw page delete Baz --yes"
    And I try "echo n | mw page undelete Foo Baz"
    Then STDERR should contain:
      """
      Restore 2 pages? [y/n]
      """
    When I try "echo n | mw page undelete Foo"
    Then the return code should be 0
    And STDERR should contain:
      """
      Restore 'Foo'? [y/n]
      """
    When I try "mw page get Foo"
    Then the return code should be 1
    # The page was recreated since; the old revisions go back into its history. A repeated title
    # counts once.
    When I run "echo c | mw page create Foo"
    And I run "mw page undelete Foo foo --reason=Oops --yes"
    Then STDOUT should be:
      """
      Success: Restored page 'Foo' (2 revisions).
      """
    When I run "mw page get Foo"
    Then STDOUT should be:
      """
      c
      """
    When I run "mw log list --type=delete --limit=1 --fields=action,title,comment --format=csv"
    Then STDOUT should be:
      """
      action,title,comment
      restore,Foo,Oops
      """
    When I try "mw page undelete Foo Bar --yes"
    Then STDERR should contain:
      """
      Error: Pages 'Foo', 'Bar' have no deleted revisions.
      """
    When I try "mw page undelete File:Nope.png --yes"
    Then STDERR should contain:
      """
      Error: Page 'File:Nope.png' has no deleted revisions.
      """

  Scenario: Page history, revision text and diffs
    Given a wiki
    And a file "/tmp/first.wiki" with:
      """
      one
      two
      """
    And a file "/tmp/second.wiki" with:
      """
      one
      three
      """
    When I run "mw page create Foo /tmp/first.wiki --summary=First"
    And I run "mw page update Foo /tmp/second.wiki --summary=Second --minor"
    And I run "mw page history Foo"
    Then STDOUT should be like:
      """
      id	timestamp	user	size	comment
      {id}	{timestamp}	Maintenance script	9	Second
      {id}	{timestamp}	Maintenance script	7	First
      """
    When I run "mw page history Foo --limit=1 --format=json --fields=minor,parent"
    Then STDOUT should be like:
      """
      [{"minor":true,"parent":{id}}]
      """
    When I run "mw page revision get $(mw page history Foo --field=id --limit=1)"
    Then STDOUT should be:
      """
      one
      three
      """
    When I run "mw page revision diff $(mw page history Foo --field=id | tail -1)"
    Then STDOUT should be like:
      """
      --- Foo ({timestamp}) - ID {id}
      +++ Foo ({timestamp}) - ID {id}
      @@ -1,2 +1,2 @@
       one
      -two
      +three
      """
    When I run "mw page revision diff $(mw page history Foo --field=id --limit=1) $(mw page history Foo --field=id | tail -1)"
    Then STDOUT should be like:
      """
      --- Foo ({timestamp}) - ID {id}
      +++ Foo ({timestamp}) - ID {id}
      @@ -1,2 +1,2 @@
       one
      -three
      +two
      """
    When I run "mw page revision diff $(mw page history Foo --field=id --limit=1)"
    Then STDOUT should be like:
      """
      Success: Revisions {id} and {id} have the same text.
      """
    When I run "printf '' | mw page update Foo - --summary=Blank"
    And I run "mw page revision diff $(mw page history Foo --field=id | sed -n 2p)"
    Then STDOUT should be like:
      """
      --- Foo ({timestamp}) - ID {id}
      +++ Foo ({timestamp}) - ID {id}
      @@ -1,2 +0,0 @@
      -one
      -three
      """
    When I run "echo four | mw page update Foo - --summary=Refill"
    And I run "mw page revision diff $(mw page history Foo --field=id | sed -n 2p)"
    Then STDOUT should be like:
      """
      --- Foo ({timestamp}) - ID {id}
      +++ Foo ({timestamp}) - ID {id}
      @@ -0,0 +1,1 @@
      +four
      """

  Scenario: History and revisions check their input and hide what was hidden
    Given a wiki
    When I try "mw page history Nope"
    Then STDERR should contain:
      """
      Error: Page 'Nope' doesn't exist.
      """
    And the return code should be 1
    When I try "mw page revision get 0"
    Then STDERR should contain:
      """
      Error: Invalid revision ID '0'.
      """
    And the return code should be 1
    When I try "mw page revision diff $(mw page history Main_Page --field=id --limit=1) 99999999"
    Then STDERR should contain:
      """
      Error: Revision 99999999 doesn't exist.
      """
    And the return code should be 1
    When I run "echo Secret | mw page create Foo - --summary=Secret"
    And I run "echo Public | mw page update Foo - --summary=Public"
    Given a file "/tmp/hide.sql" with:
      """
      UPDATE revision SET rev_deleted = 7 WHERE rev_page = (SELECT page_id FROM page WHERE page_namespace = 0 AND page_title = 'Foo') AND rev_parent_id = 0;
      """
    When I run "mw maint sql /tmp/hide.sql"
    And I run "mw page history Foo --format=json --fields=user,comment"
    Then STDOUT should be:
      """
      [{"user":"Maintenance script","comment":"Public"},{"user":null,"comment":null}]
      """
    When I try "mw page revision diff $(mw page history Foo --field=id | tail -1)"
    Then STDERR should contain:
      """
      is hidden.
      """
    And the return code should be 1
