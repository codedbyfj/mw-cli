Feature: Run Action API modules

  Scenario: Api prints the response of a module that reads
    When I run "mw api query --meta=userinfo"
    Then STDOUT should be:
      """
      {"batchcomplete":true,"query":{"userinfo":{"id":0,"name":"127.0.0.1","anon":true}}}
      """
    When I run "mw --user=Admin api query --meta=userinfo"
    Then STDOUT should be like:
      """
      {"batchcomplete":true,"query":{"userinfo":{"id":{id},"name":"Admin"}}}
      """
    When I run "mw api query --meta=siteinfo --siprop=general --formatversion=1"
    Then STDOUT should contain:
      """
      {"batchcomplete":"","query":{"general":{"mainpage":"Main Page"
      """
    When I run "mw api query --meta=siteinfo --siprop=general --format=json"
    Then STDOUT should contain:
      """
      {"batchcomplete":true,"query":{"general":{"mainpage":"Main Page"
      """
    When I run "mw api query --meta=siteinfo --siprop=general --format=xml"
    Then STDOUT should contain:
      """
      <?xml version="1.0"?><api batchcomplete=""><query><general mainpage="Main Page"
      """
    When I run "mw api query --meta=siteinfo --siprop=general --format=jsonfm"
    Then STDOUT should contain:
      """
      This is the HTML representation of the JSON format.
      """

  Scenario: Api passes an option without a value as a set boolean parameter
    When I run "mw api query --meta=userinfo --curtimestamp"
    Then STDOUT should contain:
      """
      {"batchcomplete":true,"curtimestamp":"
      """
    When I run "mw api query --meta=userinfo --no-curtimestamp"
    Then STDOUT should be:
      """
      {"batchcomplete":true,"query":{"userinfo":{"id":0,"name":"127.0.0.1","anon":true}}}
      """

  Scenario: Api prints the API's error and exits with 1
    When I try "mw api query --list=allpages --aplimit=many"
    Then the return code should be 1
    And STDOUT should contain:
      """
      {"error":{"code":"badinteger","info":"Invalid value \"many\" for integer parameter \"aplimit\"."
      """
    When I try "mw api query --exportschema=bogus"
    Then the return code should be 1
    And STDOUT should contain:
      """
      {"error":{"code":"badvalue","info":"Unrecognized value for parameter \"exportschema\": bogus."
      """
    When I try "mw api nonsense --errorformat=plaintext"
    Then the return code should be 1
    And STDOUT should contain:
      """
      {"errors":[{"code":"badvalue","text":"Unrecognized value for parameter \"action\": nonsense."
      """

  Scenario: Api refuses the parameters for browsers
    When I try "mw --user=Admin api query --meta=userinfo --origin=*"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'mw api' runs without a browser, so it takes no --origin, --crossorigin or --callback.
      """
    When I try "mw api query --meta=userinfo --callback=show"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'mw api' runs without a browser, so it takes no --origin, --crossorigin or --callback.
      """

  Scenario: Api takes the module only as its first argument
    When I try "mw api query --meta=userinfo --action=edit"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Give the module as the first argument, not as --action.
      """

  Scenario: Api refuses a parameter given more than once
    When I try "mw api query --prop=info --titles=A --titles=B --redirects --no-redirects"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Give --titles, --redirects once; join values with |.
      """

  Scenario: Api runs a module that writes as --user
    When I run "mw --user=Admin api edit --title=Sandbox --text=Hello --summary=Test --token=bogus"
    Then STDOUT should contain:
      """
      "result":"Success"
      """
    And STDOUT should not contain:
      """
      warnings
      """
    When I run "mw page get Sandbox"
    Then STDOUT should be:
      """
      Hello
      """
    # The module's prefix applies to the token too (linktoken), so this fails only after it.
    When I try "mw --user=Admin api linkaccount --linkreturnurl=http://localhost/ --linkrequests=x"
    Then the return code should be 1
    And STDOUT should contain:
      """
      {"error":{"code":"reauthenticate",
      """
    When I run "mw user create Alice"
    And I try "mw --user=Alice api protect --title=Sandbox --protections=edit=sysop"
    Then the return code should be 1
    And STDOUT should contain:
      """
      {"error":{"code":"permissiondenied",
      """

  Scenario: Api needs --user for a module that writes
    When I try "mw api edit --title=Sandbox --text=Hello"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The 'edit' module writes to the wiki, so it needs --user.
      """
    When I try "mw page get Sandbox"
    Then STDERR should contain:
      """
      Error: Page 'Sandbox' doesn't exist.
      """

  Scenario: Api refuses modules that log in or take a password
    When I try "mw --user=Admin api login --lgname=Admin --lgpassword=secret"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The 'login' module takes a password, so 'mw api' doesn't run it.
      """
    When I try "mw api validatepassword --password=secret"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The 'validatepassword' module takes a password, so 'mw api' doesn't run it.
      """
    When I try "mw --user=Admin api logout"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'mw api' has no session to log out of.
      """
