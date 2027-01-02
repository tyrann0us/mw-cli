Feature: Block and unblock users and IP addresses

  Background:
    Given a wiki

  Scenario: Block, list and unblock
    When I run "mw user create Alice"
    And I run "mw --user=Admin block create alice --expiry='1 week' --reason=Spam"
    Then STDOUT should be like:
      """
      Success: Blocked 'Alice' until {timestamp} (block {id}).
      """
    When I run "mw block create 192.0.2.0/24 --reason=Proxy"
    Then STDOUT should be like:
      """
      Success: Blocked '192.0.2.0/24' indefinitely (block {id}).
      """
    When I run "mw maint sql --json --query='SELECT bl_anon_only, bl_create_account, bl_enable_autoblock FROM block ORDER BY bl_id'"
    Then STDOUT should be:
      """
      [
          {
              "bl_anon_only": "0",
              "bl_create_account": "1",
              "bl_enable_autoblock": "1"
          },
          {
              "bl_anon_only": "1",
              "bl_create_account": "1",
              "bl_enable_autoblock": "0"
          }
      ]
      """
    When I run "mw block list"
    Then STDOUT should be like:
      """
      id	target	expiry	reason
      {id}	192.0.2.0/24	infinity	Proxy
      {id}	Alice	{timestamp}	Spam
      """
    When I run "mw block list --limit=1 --format=json --fields=target,by,expiry,sitewide"
    Then STDOUT should be:
      """
      [{"target":"192.0.2.0/24","by":"Maintenance script","expiry":"infinity","sitewide":true}]
      """
    When I run "mw block list --field=by --limit=2"
    Then STDOUT should be:
      """
      Maintenance script
      Admin
      """
    When I run "mw log list --type=block --limit=1 --fields=action,title,user,comment --page=User:Alice"
    Then STDOUT should be:
      """
      action	title	user	comment
      block	User:Alice	Admin	Spam
      """
    When I run "echo n | mw block delete Alice"
    And I run "mw block list --format=count"
    Then STDOUT should be:
      """
      2
      """
    When I run "mw block delete Alice --reason=Appeal --yes"
    Then STDOUT should be:
      """
      Success: Unblocked 'Alice'.
      """
    When I run "mw block delete '#'$(mw block list --field=id) --yes"
    Then STDOUT should be:
      """
      Success: Unblocked '192.0.2.0/24'.
      """
    When I run "mw block list --format=count"
    Then STDOUT should be:
      """
      0
      """

  Scenario: Block email and the talk page, and replace a block
    When I run "mw user create Alice"
    And I run "mw block create Alice --replace --reason=Spam --block-email --block-talk"
    Then STDOUT should be like:
      """
      Success: Blocked 'Alice' indefinitely (block {id}).
      """
    When I run "mw block list --format=json --fields=target,expiry,reason,email_blocked,talk_blocked"
    Then STDOUT should be:
      """
      [{"target":"Alice","expiry":"infinity","reason":"Spam","email_blocked":true,"talk_blocked":true}]
      """
    When I run "mw block list --field=id > /tmp/block-id"
    And I run "mw block create alice --replace --block-talk --reason=Spam --block-email"
    Then STDERR should contain:
      """
      Warning: No change: 'Alice' already has this block.
      """
    When I run "mw --user=Admin block create Alice --replace --expiry='1 week' --block-talk"
    Then STDOUT should be like:
      """
      Success: Changed the block of 'Alice', now sitewide until {timestamp} (block {id}).
      """
    When I run "mw block list --fields=target,by,expiry,reason,email_blocked,talk_blocked"
    Then STDOUT should be like:
      """
      target	by	expiry	reason	email_blocked	talk_blocked
      Alice	Admin	{timestamp}		false	true
      """
    When I run "mw block list --field=id | diff - /tmp/block-id"
    And I run "mw log list --type=block --fields=action,title,user"
    Then STDOUT should be:
      """
      action	title	user
      reblock	User:Alice	Admin
      block	User:Alice	Maintenance script
      """

  Scenario: Replacing a partial block makes it sitewide
    When I run "mw user create Alice"
    Given a file "/tmp/partial.php" with:
      """
      $services = MediaWiki\MediaWikiServices::getInstance();
      $admin = $services->getUserFactory()->newFromName('Admin');
      $page = new MediaWiki\Block\Restriction\NamespaceRestriction(0, NS_MAIN);
      $services->getBlockUserFactory()->newBlockUser('Alice', $admin, 'infinity', '', [], [$page])->placeBlockUnsafe();
      """
    When I run "mw maint eval < /tmp/partial.php"
    And I run "mw block list --format=json --fields=target,sitewide"
    Then STDOUT should be:
      """
      [{"target":"Alice","sitewide":false}]
      """
    When I run "mw block create Alice --replace"
    Then STDOUT should be like:
      """
      Success: Changed the block of 'Alice', now sitewide indefinitely (block {id}).
      """
    When I run "mw block list --format=json --fields=target,sitewide,email_blocked,talk_blocked"
    Then STDOUT should be:
      """
      [{"target":"Alice","sitewide":true,"email_blocked":false,"talk_blocked":false}]
      """
    When I run "mw maint sql --query='SELECT COUNT(*) AS n FROM ipblocks_restrictions' --json"
    Then STDOUT should contain:
      """
      "n": "0"
      """

  Scenario: Blocks that can't be replaced
    When I run "mw user create Alice"
    And I run "mw block create Alice --reason=First"
    Given a file "/tmp/hide.sql" with:
      """
      UPDATE block SET bl_deleted = 1;
      """
    When I run "mw maint sql /tmp/hide.sql"
    And I try "mw block create Alice --replace"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The block of 'Alice' is hidden or hides the user name, and --replace would reveal it. Change it on Special:Block.
      """
    # A second block of the same user, as $wgEnableMultiBlocks allows.
    Given a file "/tmp/second.sql" with:
      """
      UPDATE block SET bl_deleted = 0;
      INSERT INTO block (bl_target, bl_by_actor, bl_reason_id, bl_timestamp, bl_expiry, bl_sitewide)
      SELECT bl_target, bl_by_actor, bl_reason_id, bl_timestamp, bl_expiry, 1 FROM block;
      """
    When I run "mw maint sql /tmp/second.sql"
    And I try "mw block create Alice --replace --reason=New"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'Alice' has several blocks (#
      """
    And STDERR should contain:
      """
      ), and --replace can change only a single one. Delete the others by ID first.
      """
    When I run "mw block list --field=reason"
    Then STDOUT should be:
      """
      First
      First
      """

  Scenario: Block options that would have no effect
    When I run "mw user create Alice"
    And I try "mw block create 192.0.2.0/24 --block-email"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --block-email needs a user name, as only users can send email.
      """
    When I try "MW_CLI_TEST_NO_USER_EMAIL=1 mw block create Alice --block-email"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --block-email has no effect: users of this wiki can't send email to each other ($wgEnableUserEmail is off).
      """
    When I try "MW_CLI_TEST_NO_BLOCKED_TALK=1 mw block create Alice --block-talk"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --block-talk has no effect: on this wiki, no block lets the target edit their own talk page ($wgBlockAllowsUTEdit is off).
      """
    When I run "mw block list --format=count"
    Then STDOUT should be:
      """
      0
      """

  Scenario: List leaves out expired blocks and hidden targets
    When I run "mw user create Alice"
    And I run "mw block create Alice"
    And I run "mw block create 192.0.2.1"
    And I run "mw block create 192.0.2.2"
    Given a file "/tmp/block.sql" with:
      """
      UPDATE block SET bl_deleted = 1 WHERE bl_target = (SELECT bt_id FROM block_target WHERE bt_user_text = 'Alice');
      UPDATE block SET bl_expiry = '20010101000000' WHERE bl_target = (SELECT bt_id FROM block_target WHERE bt_address = '192.0.2.1');
      """
    When I run "mw maint sql /tmp/block.sql"
    And I run "mw block list --field=target"
    Then STDOUT should be:
      """
      192.0.2.2
      """
    When I run "mw block delete Alice --yes"
    Then STDOUT should be like:
      """
      Success: Unblocked '#{id}'.
      """

  Scenario: Delete an autoblock by its ID
    When I run "mw user create Alice"
    And I run "mw block create Alice"
    Given a file "/tmp/autoblock.php" with:
      """
      $store = MediaWiki\MediaWikiServices::getInstance()->getDatabaseBlockStore();
      echo $store->doAutoblock($store->newFromTarget('Alice'), '192.0.2.9');
      """
    When I run "mw maint eval < /tmp/autoblock.php | tr -d '[:space:]' > /tmp/autoblock-id"
    And I try "mw block delete 192.0.2.9 --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '192.0.2.9' isn't blocked.
      """
    # The address can still get a block of its own.
    When I run "mw block create 192.0.2.9 --replace"
    Then STDOUT should be like:
      """
      Success: Blocked '192.0.2.9' indefinitely (block {id}).
      """
    When I run "mw block delete '#'$(cat /tmp/autoblock-id) --yes"
    Then STDOUT should be like:
      """
      Success: Unblocked '#{id}'.
      """
    And STDOUT should not contain:
      """
      192.0.2.9
      """

  Scenario: Errors
    When I try "mw block create 'Foo#bar'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid user name or IP address 'Foo#bar'.
      """
    When I try "mw block create '#1'"
    Then STDERR should contain:
      """
      Error: Invalid user name or IP address '#1'.
      """
    When I try "mw block delete 'Foo#bar' --yes"
    Then STDERR should contain:
      """
      Error: Invalid user name or IP address 'Foo#bar'.
      """
    When I try "mw block create 300.0.2.1"
    Then STDERR should contain:
      """
      Error: Invalid user name or IP address '300.0.2.1'.
      """
    When I try "mw block create Nobody"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: There is no user by the name "Nobody".
      """
    When I try "mw block create 192.0.2.1 --expiry=2001-01-01"
    Then STDERR should contain:
      """
      Error: Invalid expiry '2001-01-01'. Use a future time like '1 week' or 'infinite'.
      """
    # PHP reads these as times of today, 20:30 and 20:25:12.
    When I try "mw block create 192.0.2.1 --expiry=2030"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid expiry '2030'. Use a future time like '1 week' or 'infinite'.
      """
    When I try "mw block create 192.0.2.1 --expiry='202512 UTC'"
    Then the return code should be 1
    When I run "mw block create 192.0.2.9 --expiry='2 days 18:00'"
    Then STDOUT should contain:
      """
      Success: Blocked '192.0.2.9' until
      """
    When I try "mw block create 192.0.2.1 --expiry=sometime"
    Then STDERR should contain:
      """
      Error: Invalid expiry 'sometime'. Use a future time like '1 week' or 'infinite'.
      """
    When I run "mw block create 192.0.2.1"
    And I try "mw block create 192.0.2.1 --no-replace"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '192.0.2.1' is already blocked. Use --replace to change the block.
      """
    When I run "mw block delete 192.0.2.2 --yes"
    Then STDERR should contain:
      """
      Warning: '192.0.2.2' isn't blocked.
      """
    When I run "mw block create 198.51.100.0/24"
    And I try "mw block delete 198.51.100.7 --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '198.51.100.7' isn't blocked itself, only as part of '198.51.100.0/24'.
      """
    When I try "mw block delete 198.51.100.0/25 --yes"
    Then STDERR should contain:
      """
      Error: '198.51.100.0/25' isn't blocked itself, only as part of '198.51.100.0/24'.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw block create 192.0.2.3"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
