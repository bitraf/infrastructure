<?php

use MediaWiki\Auth\AbstractPrimaryAuthenticationProvider;
use MediaWiki\Auth\AuthenticationRequest;
use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Auth\PasswordAuthenticationRequest;
use MediaWiki\Auth\TemporaryPasswordAuthenticationRequest;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\User\Options\UserOptionsManager;
use MediaWiki\User\UserRigorOptions;

/**
 * Logs users in with their p2k16 username and password.
 *
 * Accounts are looked up one at a time in the p2k16 database, through its
 * wiki_account() function. Wiki accounts are created on first login. Passwords
 * can only be changed in p2k16.
 *
 * Enabled through $wgAuthManagerAutoConfig in LocalSettings.php.
 */
class P2k12PrimaryAuthenticationProvider extends AbstractPrimaryAuthenticationProvider
{
  private UserOptionsManager $userOptionsManager;
  private string $connection;

  /** @var array<string, array|null> Accounts already looked up, by lowercase username */
  private array $accounts = [];

  /**
   * @param UserOptionsManager $userOptionsManager
   * @param array $params
   *  - connection: libpq connection string for the p2k16 database
   */
  public function __construct(UserOptionsManager $userOptionsManager, array $params) {
    $this->userOptionsManager = $userOptionsManager;
    $this->connection = $params['connection'];
  }

  /**
   * @return array|null Row with name, email and password. Null if there is no such account.
   * @throws RuntimeException If the p2k16 database can't be queried
   */
  private function findAccount(string $username): ?array {
    $key = strtolower($username);

    if (!array_key_exists($key, $this->accounts)) {
      // Warnings are silenced because they would be shown to the user. Failures are logged below.
      $db = @pg_connect($this->connection);
      $result = $db ? @pg_query_params($db, 'SELECT name, email, password FROM wiki_account($1)', [$key]) : false;

      if (!$result) {
        $this->logger->error('p2k16 database lookup failed: {error}', [
          'error' => $db ? pg_last_error($db) : 'could not connect',
        ]);
        throw new RuntimeException('p2k16 database lookup failed');
      }

      $rows = pg_fetch_all($result);

      // p2k16 usernames can differ only by case. Don't guess which one it is.
      $this->accounts[$key] = count($rows) === 1 ? $rows[0] : null;
    }

    return $this->accounts[$key];
  }

  public function getAuthenticationRequests($action, array $options) {
    return $action === AuthManager::ACTION_LOGIN ? [new PasswordAuthenticationRequest()] : [];
  }

  public function beginPrimaryAuthentication(array $reqs) {
    $req = AuthenticationRequest::getRequestByClass($reqs, PasswordAuthenticationRequest::class);

    if (!$req || $req->username === null || $req->password === null)
      return AuthenticationResponse::newAbstain();

    $username = $this->userNameUtils->getCanonical($req->username, UserRigorOptions::RIGOR_USABLE);

    if ($username === false)
      return AuthenticationResponse::newAbstain();

    try {
      $account = $this->findAccount($username);
    } catch (RuntimeException $e) {
      return AuthenticationResponse::newFail(wfMessage('externaldberror'));
    }

    // password_verify() accepts every crypt() format, including p2k16's $2b$ and $6$.
    if (!$account || !password_verify($req->password, $account['password'] ?? ''))
      return AuthenticationResponse::newFail(wfMessage('wrongpassword'));

    return AuthenticationResponse::newPass($username);
  }

  public function testUserExists($username, $flags = 0) {
    $username = $this->userNameUtils->getCanonical($username, UserRigorOptions::RIGOR_USABLE);

    try {
      return $username !== false && $this->findAccount($username) !== null;
    } catch (RuntimeException $e) {
      return false;
    }
  }

  /** Fill in the profile of a wiki account created on first login. */
  public function autoCreatedAccount($user, $source) {
    try {
      $account = $this->findAccount($user->getName());
    } catch (RuntimeException $e) {
      return;
    }

    if (!$account)
      return;

    $user->setRealName($account['name'] ?? '');

    if (Sanitizer::validateEmail($account['email'])) {
      $user->setEmail($account['email']);
      $user->setEmailAuthenticationTimestamp(wfTimestampNow());
    }

    // AuthManager saves the user and its options after this returns.
    foreach (['enotifwatchlistpages', 'enotifusertalkpages', 'enotifminoredits'] as $option)
      $this->userOptionsManager->setOption($user, $option, 1);
  }

  public function providerAllowsAuthenticationDataChange(AuthenticationRequest $req, $checkData = true) {
    // Passwords, including e-mailed temporary ones, are managed in p2k16.
    if ($req instanceof PasswordAuthenticationRequest || $req instanceof TemporaryPasswordAuthenticationRequest)
      return StatusValue::newFatal('authmanager-change-not-supported');

    return StatusValue::newGood('ignored');
  }

  public function providerChangeAuthenticationData(AuthenticationRequest $req) {
  }

  public function accountCreationType() {
    return self::TYPE_NONE;
  }

  public function beginPrimaryAccountCreation($user, $creator, array $reqs) {
    throw new BadMethodCallException('Accounts are created in p2k16');
  }
}
