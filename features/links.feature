Feature: List links between pages

  Background:
    Given a wiki
    When I run "echo 'See [[Target]]. {{Greeting}}' | mw maint edit Linker"
    And I run "echo 'Also [[target]]' | mw maint edit Help:Linker"
    And I run "echo 'Nothing here' | mw maint edit Loner"
    And I run "mw maint runJobs --quiet"

  Scenario: Backlinks lists the linking pages
    When I run "mw backlinks Target"
    Then STDOUT should be like:
      """
      id	title
      {id}	Linker
      {id}	Help:Linker
      """
    When I run "mw backlinks Target --namespace=help --format=json --fields=title,namespace"
    Then STDOUT should be:
      """
      [{"title":"Help:Linker","namespace":12}]
      """
    When I run "mw backlinks Target --namespace=0 --field=title"
    Then STDOUT should be:
      """
      Linker
      """
    When I run "mw backlinks Target --limit=1 --field=title"
    Then STDOUT should be:
      """
      Linker
      """
    When I run "mw backlinks Loner --format=count"
    Then STDOUT should be:
      """
      0
      """

  Scenario: Transclusions lists the pages that use a template
    When I run "mw transclusions Greeting --field=title"
    Then STDOUT should be:
      """
      Linker
      """
    When I run "mw transclusions Greeting --format=ids"
    Then STDOUT should be like:
      """
      {id}
      """
    When I run "mw transclusions Greeting --limit=1 --format=count"
    Then STDOUT should be:
      """
      1
      """
    When I run "mw transclusions Template:Greeting --namespace='Help talk' --format=count"
    Then STDOUT should be:
      """
      0
      """

  Scenario: Page links lists the links, templates and categories of a page
    When I run "echo '[[Target]] [[Help:Linker]] {{Greeting}} [[File:Logo.png]] [[Category:Fruit]] [[Category:Apple]]' | mw maint edit Hub"
    And I run "mw maint runJobs --quiet"
    And I run "mw page links Hub"
    Then STDOUT should be:
      """
      type	title
      link	Target
      link	Template:Greeting
      link	Help:Linker
      template	Template:Greeting
      file	File:Logo.png
      category	Category:Apple
      category	Category:Fruit
      category	Category:Pages with broken file links
      """
    When I run "mw page links Hub --type=category --format=json --fields=title,namespace"
    Then STDOUT should be:
      """
      [{"title":"Category:Apple","namespace":14},{"title":"Category:Fruit","namespace":14},{"title":"Category:Pages with broken file links","namespace":14}]
      """
    When I run "mw page links Hub --type=link --limit=1 --field=title"
    Then STDOUT should be:
      """
      Target
      """
    When I run "mw page links Hub --limit=3 --field=title"
    Then STDOUT should be:
      """
      Target
      Template:Greeting
      Help:Linker
      """
    When I run "mw page links Loner --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I try "mw page links Hub --type=image"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown type 'image'. Use one of: category, file, link, template.
      """
    When I try "mw page links Nowhere"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'Nowhere' doesn't exist.
      """

  Scenario: Bad titles and namespaces fail
    When I try "mw backlinks '[[Target'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid title '[[Target'.
      """
    When I try "mw backlinks Special:Version"
    Then STDERR should contain:
      """
      Error: Invalid title 'Special:Version'.
      """
    When I try "mw backlinks '#Section'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid title '#Section'.
      """
    When I try "mw transclusions '#Section'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid title '#Section'.
      """
    When I try "mw transclusions Template:Greeting --namespace=Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown namespace 'Nope'.
      """
    When I try "mw backlinks Target --namespace=99"
    Then STDERR should contain:
      """
      Error: Unknown namespace '99'.
      """
    When I try "mw backlinks Target --namespace="
    Then STDERR should contain:
      """
      Error: Unknown namespace ''.
      """
