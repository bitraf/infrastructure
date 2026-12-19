<?php

use MediaWiki\Auth\AbstractPrimaryAuthenticationProvider;
use MediaWiki\Auth\AuthenticationRequest;
use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Auth\PasswordAuthenticationRequest;
use MediaWiki\Auth\TemporaryPasswordAuthenticationRequest;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\User\UserRigorOptions;

/**
 * Logs users in with their p2k16 username and password.
 *
 * p2k16 checks the password. Wiki accounts are created on first login.
 * Passwords can only be changed in p2k16.
 *
 * Enabled through $wgAuthManagerAutoConfig in LocalSettings.php.
 */
class P2k12PrimaryAuthenticationProvider extends AbstractPrimaryAuthenticationProvider {
    private $http;
    private $useroptions;
    private $loginurl;

    /** The p2k16 account that just logged in, used if its wiki account has to be created */
    private $account = null;

    public function __construct($http, $useroptions, $loginurl) {
        $this->http = $http;
        $this->useroptions = $useroptions;
        $this->loginurl = $loginurl;
    }

    public function getAuthenticationRequests($action, array $options) {
        // Only show the username and password fields when logging in.
        if($action == AuthManager::ACTION_LOGIN) {
            return array(new PasswordAuthenticationRequest());
        }

        return array();
    }

    public function beginPrimaryAuthentication(array $reqs) {
        // Get the username and password from the login form.
        $form = AuthenticationRequest::getRequestByClass($reqs, PasswordAuthenticationRequest::class);

        if(!$form || $form->username === null || $form->password === null) {
            return AuthenticationResponse::newAbstain();
        }

        // Get the username the way MediaWiki writes it.
        $wikiusername = $this->userNameUtils->getCanonical($form->username, UserRigorOptions::RIGOR_USABLE);

        if($wikiusername === false) {
            return AuthenticationResponse::newAbstain();
        }

        // MediaWiki turns underscores into spaces. p2k16 allows underscores, but not spaces.
        $p2k16username = str_replace(" ", "_", $wikiusername);

        // Build the request.
        $data = array(
            "username" => $p2k16username,
            "password" => $form->password
        );

        $json = json_encode($data);

        $options = array(
            "method" => "POST",
            "postData" => $json,
            "timeout" => 10
        );

        // Ask p2k16 if the password is correct.
        $request = $this->http->create($this->loginurl, $options, __METHOD__);
        $request->setHeader("Content-Type", "application/json");
        $request->execute();

        $status = $request->getStatus();

        // p2k16 answers 400 when the username or password is wrong.
        if($status == 400) {
            return AuthenticationResponse::newFail(wfMessage("wrongpassword"));
        }

        // Anything other than 200 means that something is wrong with p2k16.
        if($status != 200) {
            return $this->p2k16Error($status);
        }

        // Read the account from the answer.
        $content = $request->getContent();
        $answer = json_decode($content, true);

        if(!isset($answer["account"])) {
            return $this->p2k16Error($status);
        }

        // autoCreatedAccount() needs the name and email.
        $this->account = $answer["account"];

        return AuthenticationResponse::newPass($wikiusername);
    }

    private function p2k16Error($status) {
        $this->logger->error("p2k16 login failed with HTTP status ".$status);

        return AuthenticationResponse::newFail(wfMessage("externaldberror"));
    }

    /** Fill in the profile of a wiki account created on first login. */
    public function autoCreatedAccount($user, $source) {
        if(isset($this->account["name"])) {
            $user->setRealName($this->account["name"]);
        }

        if(isset($this->account["email"])) {
            $email = $this->account["email"];

            if(Sanitizer::validateEmail($email)) {
                $user->setEmail($email);
                $user->setEmailAuthenticationTimestamp(wfTimestampNow());
            }
        }

        // Turn on email notifications. AuthManager saves the user and its options after this returns.
        $this->useroptions->setOption($user, "enotifwatchlistpages", 1);
        $this->useroptions->setOption($user, "enotifusertalkpages", 1);
        $this->useroptions->setOption($user, "enotifminoredits", 1);
    }

    public function testUserExists($username, $flags = 0) {
        // p2k16 only tells when given the right password.
        return false;
    }

    public function providerAllowsAuthenticationDataChange(AuthenticationRequest $req, $checkData = true) {
        // Passwords, including e-mailed temporary ones, are managed in p2k16.
        if($req instanceof PasswordAuthenticationRequest) {
            return StatusValue::newFatal("authmanager-change-not-supported");
        }

        if($req instanceof TemporaryPasswordAuthenticationRequest) {
            return StatusValue::newFatal("authmanager-change-not-supported");
        }

        return StatusValue::newGood("ignored");
    }

    public function providerChangeAuthenticationData(AuthenticationRequest $req) {
    }

    public function accountCreationType() {
        return self::TYPE_NONE;
    }

    public function beginPrimaryAccountCreation($user, $creator, array $reqs) {
        throw new BadMethodCallException("Accounts are created in p2k16");
    }
}
