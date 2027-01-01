Feature: Manage Cargo tables

  Background:
    Given a wiki

  Scenario: Recreate fails when Cargo is not loaded
    When I try "mw cargo recreate Books"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: `mw cargo recreate` needs the Cargo extension.
      """

  Scenario: Recreate a Cargo table from the pages that store data in it
    Given a file "/tmp/book-template.wiki" with:
      """
      <noinclude>{{#cargo_declare:_table=Books|Author=String}}</noinclude><includeonly>{{#cargo_store:_table=Books|Author={{{author|}}}}}</includeonly>
      """
    And a file "/tmp/books.sql" with:
      """
      SELECT Author FROM cargo__Books ORDER BY Author;
      """
    When I run "MW_CLI_TEST_CARGO=1 mw maint update --quick"
    And I run "MW_CLI_TEST_CARGO=1 mw page create Template:Book < /tmp/book-template.wiki"
    And I run "echo '{{Book|author=Ursula}}' | MW_CLI_TEST_CARGO=1 mw page create Dispossessed"
    And I run "echo '{{Book|author=Octavia}}' | MW_CLI_TEST_CARGO=1 mw page create Kindred"
    And I try "MW_CLI_TEST_CARGO=1 mw cargo recreate Movies"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No template declares the Cargo table 'Movies'.
      """
    When I try "MW_CLI_TEST_CARGO=1 MW_CLI_TEST_READ_ONLY=Maintenance mw cargo recreate Books"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    When I run "MW_CLI_TEST_CARGO=1 mw cargo recreate Books"
    Then STDOUT should contain:
      """
      Recreating data for Cargo table Books
      """
    And STDOUT should contain:
      """
      Success: Recreated the Cargo table 'Books'.
      """
    When I run "MW_CLI_TEST_CARGO=1 mw maint sql --json /tmp/books.sql"
    Then STDOUT should contain:
      """
      "Octavia"
      """
    And STDOUT should contain:
      """
      "Ursula"
      """
    When I run "echo n | MW_CLI_TEST_CARGO=1 mw cargo recreate"
    Then STDERR should contain:
      """
      Recreate every Cargo table? [y/n]
      """
    And STDOUT should not contain:
      """
      Success:
      """
    When I run "MW_CLI_TEST_CARGO=1 mw --quiet cargo recreate --yes"
    Then STDOUT should not contain:
      """
      Recreating data
      """
    And STDOUT should not contain:
      """
      Success:
      """
    When I run "MW_CLI_TEST_CARGO=1 mw maint sql --json /tmp/books.sql"
    Then STDOUT should contain:
      """
      "Ursula"
      """
    When I run "MW_CLI_TEST_CARGO=1 mw --quiet maint Cargo:cargoRecreateData --table=Books --replacement"
    And I try "MW_CLI_TEST_CARGO=1 mw cargo recreate Books"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The Cargo table 'Books' has a replacement table that wasn't switched in. Switch it in or delete it first.
      """
    When I try "MW_CLI_TEST_CARGO=1 mw cargo recreate --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The Cargo table 'Books' has a replacement table that wasn't switched in.
      """

  Scenario: List Cargo tables and fields and query them
    When I try "mw cargo tables"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: `mw cargo tables` needs the Cargo extension.
      """
    Given a file "/tmp/book-template.wiki" with:
      """
      <noinclude>{{#cargo_declare:_table=Books|Author=String|Year=Integer|Tags=List (,) of String|Finished=Date}}</noinclude><includeonly>{{#cargo_store:_table=Books|Author={{{author|}}}|Year={{{year|}}}|Tags={{{tags|}}}|Finished={{{finished|}}}}}</includeonly>
      """
    When I run "MW_CLI_TEST_CARGO=1 mw maint update --quick"
    And I run "MW_CLI_TEST_CARGO=1 mw cargo tables"
    Then STDOUT should be:
      """
      name	rows	fields
      """
    When I run "MW_CLI_TEST_CARGO=1 mw page create Template:Book < /tmp/book-template.wiki"
    And I run "echo '{{Book|author=Ursula & Co|year=1974|tags=space,anarchy|finished=2020-05-01}}' | MW_CLI_TEST_CARGO=1 mw page create Dispossessed"
    And I run "echo '{{Book|author=Octavia|year=1979}}' | MW_CLI_TEST_CARGO=1 mw page create Kindred"
    And I run "MW_CLI_TEST_CARGO=1 mw --quiet cargo recreate Books"
    And I run "MW_CLI_TEST_CARGO=1 mw cargo tables --format=csv"
    Then STDOUT should be:
      """
      name,rows,fields
      Books,2,4
      """
    When I run "MW_CLI_TEST_CARGO=1 mw cargo fields Books --format=csv"
    Then STDOUT should be:
      """
      name,type,list
      Author,String,false
      Year,Integer,false
      Tags,String,true
      Finished,Date,false
      """
    When I try "MW_CLI_TEST_CARGO=1 mw cargo fields Movies"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown Cargo table 'Movies'.
      """
    # Values come out as stored, not escaped for HTML, and only the fields asked for.
    When I run "MW_CLI_TEST_CARGO=1 mw cargo query --tables=Books --fields=_pageName=Book,Author,Year,Tags,Finished --orderby=Year --format=csv"
    Then STDOUT should be:
      """
      Book,Author,Year,Tags,Finished
      Dispossessed,"Ursula & Co",1974,"space,anarchy",2020-05-01
      Kindred,Octavia,1979,,
      """
    When I run "MW_CLI_TEST_CARGO=1 mw cargo query --tables=Books --fields=Author --where='Year > 1975' --format=json"
    Then STDOUT should be:
      """
      [{"Author":"Octavia"}]
      """
    When I run "MW_CLI_TEST_CARGO=1 mw cargo query --tables=Books --fields='Author,COUNT(*)=Count' --group-by=Author --orderby='Author DESC' --limit=1 --field=Author"
    Then STDOUT should be:
      """
      Ursula & Co
      """
    And STDERR should contain:
      """
      Warning: There are more results than shown.
      """
    When I run "MW_CLI_TEST_CARGO=1 mw cargo query --tables=Books --fields=Author --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """

    When I run "MW_CLI_TEST_CARGO=1 mw cargo query --tables=Books --where='Year > 2000' --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I try "MW_CLI_TEST_CARGO=1 mw cargo query --tables=Books --fields=Books.Author,Author"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Fields share the alias 'Author'. Give each its own.
      """
    When I try "MW_CLI_TEST_CARGO=1 mw cargo query --tables=Movies"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Table Movies not found.
      """
