<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\UserNotEnrolledException;
use App\Model;
use App\Services\Logger;
use Nette;
use Nette\Security;
use Nette\Utils\DateTime;
//use Nette\Utils\Strings;


/**
 * Autenticator
 * Last change 23.10.2025
 * 
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2021 - 2025 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.2
 */
class Authenticator implements Security\Authenticator
{
  private $passwords;
  private $request;

  /** @var Model\User_main */
  private $pv_user;

  const NAME = 'audit';

  /** Maximálna doba dočasného zablokovania po zlých heslách [s] */
  const LOCKOUT_MAX_SECONDS = 900;

  public function __construct(
    Model\User_main $pv_user,
    Security\Passwords $passwords,
    Nette\Http\Request $request
  ) {
    $this->pv_user = $pv_user;
    $this->passwords = $passwords;
    $this->request = $request;
  }

  private function badPasswordAction($id, $badPwdCount, $lockoutTime, $ip, $browser)
  {
    $this->pv_user->save($id, [
      'id_user_state' => 91,
      'bad_pwds_count' => $badPwdCount,
      'locked_out_until' => $lockoutTime,
      'last_error_time' => new DateTime(),
      'last_error_ip' => $ip,
      'last_error_browser' => $browser,
    ]);
  }

  private function loginOkAction($userData, $ip, $browser)
  {
    $this->pv_user->save($userData->id, [
      'id_user_state' => 10,
      'bad_pwds_count' => 0,
      'cur_login_time' => new DateTime(),
      'cur_login_ip' => $ip,
      'cur_login_browser' => $browser,
      'prev_login_time' => $userData->cur_login_time,
      'prev_login_ip' => $userData->cur_login_ip,
      'prev_login_browser' => $userData->cur_login_browser
    ]);
  }

  /**
   * Performs an authentication.
   * @param string $email
   * @param string $password
   * @return Nette\Security\SimpleIdentity
   * @throws Nette\Security\AuthenticationException 
   *  IDENTITY_NOT_FOUND = 1
   *  INVALID_CREDENTIAL = 2
   *  FAILURE = 3
   *  NOT_APPROVED = 4 
   *  Pridané:
   *  locked by the system administrator = 5
   *  temporarily locked = 6*/
  public function authenticate(string $email, string $password): Security\SimpleIdentity
  {
    $ip = $this->request->getRemoteAddress();
    $ua = $this->request->getHeader('User-Agent') . ' / ' . $this->request->getHeader('Accept-Language');

    $userData = $this->pv_user->getUserBy(['email' => $email]);
    //dumpe($userData);
    if (!$userData) {
      Logger::log(self::NAME, Logger::ERROR, "[{$ip}] Login: nenajdeny uzivatel s emailem: {$email}, '{$ua}'");
      throw new Security\AuthenticationException('', 1);
    }
    if ($userData->id_user_state == 1) {
      Logger::log(self::NAME, Logger::ERROR, "[{$ip}] Login: {$email} state=1 ");
      throw new UserNotEnrolledException('');
    } else if ($userData->id_user_state == 90) {
      Logger::log(self::NAME, Logger::ERROR, "[{$ip}] Login: {$email} state=90, '{$ua}'");
      throw new Security\AuthenticationException('', 5);
    } else if ($userData->id_user_state == 91) {
      $lockoutTime = (DateTime::from($userData->locked_out_until))->getTimestamp();
      if ($lockoutTime > time()) {
        $rest = $lockoutTime - time();
        Logger::log(self::NAME, Logger::ERROR, "[{$ip}] Login: {$email} state=91 for {$rest} sec; '{$ua}'");
        throw new Security\AuthenticationException((string)$rest, 6);
      }
    } else if ($userData->id_user_state == 10) {
      // OK, korektny stav
    }

    if (!$this->passwords->verify($password, $userData->phash)) {
      $badPwdCount = $userData->bad_pwds_count + 1;
      Logger::log(self::NAME, Logger::ERROR, "[{$ip}] Login: chybne heslo pre {$email}, badPwdCount={$badPwdCount}, '{$ua}'");

      // Exponenciálne predlžovanie blokovania, ale max. LOCKOUT_MAX_SECONDS (ochrana pred zablokovaním účtu útočníkom na dni)
      $delay = min(2 ** min($badPwdCount, 20), self::LOCKOUT_MAX_SECONDS);
      $lockoutTime = (new DateTime())->setTimestamp(time() + $delay);
      $this->badPasswordAction($userData->id, $badPwdCount, $lockoutTime, $ip, $ua);

      throw new Security\AuthenticationException('', 2);
    }

    // pokud heslo potrebuje rehash, rehashnout
    if ($this->passwords->needsRehash($userData->phash)) {
      $this->pv_user->save($userData->id, ['phash' => $this->passwords->hash($password)]);
    }

    $this->loginOkAction($userData, $this->request->getRemoteAddress(), $ua);

    Logger::log(self::NAME, Logger::INFO, "[{$ip}] Login: prihlaseny {$email} v roli '{$userData->user_roles->name}', '{$ua}'");

    $role = $userData->user_roles->role;
    //$role = Strings::split($userData->role, '~,\s*~');
    $user_ident_data =  [
      'email' => $userData->email,
      'prefix' => $userData->prefix,
      'comm_id' => $this->passwords->hash($userData->email . date('Y-m-d H:i:s')), // na komunikacny token
      'id_user_roles' => $userData->id_user_roles
    ];
    return new Security\SimpleIdentity($userData->id, $role, $user_ident_data);
  }
}
