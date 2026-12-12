<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use Closure;
use DomainException;

final readonly class EmailAccess
{
    /** @param Closure(string,string,string):void $deliver */
    public function __construct(private Storage $db, private Closure $deliver) {}

    /** @param array<string,string> $fields */
    public function submit(string $action, array $fields): ?string
    {
        $password = $fields['password'] ?? '';
        if ($action === 'verify' || $action === 'reset') {
            if ($action === 'reset') {
                self::validatePassword($password);
            }
            return $this->consume($action, $fields['token'] ?? '', $password);
        }
        $email = strtolower(trim($fields['email'] ?? ''));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254) {
            throw new DomainException('Bitte gib eine gültige E-Mail-Adresse ein.');
        }
        $name = trim($fields['name'] ?? '');
        if ($action === 'login') {
            return $this->login($email,$password);
        }
        if ($action === 'register') {
            self::validatePassword($password);
            if ($name === '' || preg_match('//u',$name) !== 1 || strlen($name)>160 || ($fields['consent'] ?? '') !== 'yes') {
                throw new DomainException('Prüfe deinen Anzeigenamen und die Zustimmung.');
            }
        }
        if (!in_array($action,['register','resend','forgot'],true)) {
            throw new DomainException('Unbekannte Aktion.');
        }
        $kind = $action === 'forgot' ? 'reset' : 'verify';
        $token = $this->db->write(function () use ($action,$email,$kind,$name,$password): ?string {
            $exists = $this->db->query('SELECT 1 FROM email_accounts WHERE email=?',[$email])->fetchColumn() !== false;
            if (($kind === 'reset') !== $exists) {
                return null;
            }
            $old = $this->db->query('SELECT name,password,issued FROM email_tokens WHERE email=? AND kind=?',[$email,$kind])->fetch(\PDO::FETCH_ASSOC);
            if (is_array($old) && is_int($old['issued']) && $old['issued'] > time()-60) {
                return null;
            }
            $hash = null;
            if ($action === 'resend') {
                if (!is_array($old) || !is_string($old['name']) || !is_string($old['password'])) {
                    return null;
                }
                $name = $old['name'];
                $hash = $old['password'];
            } elseif ($action === 'register') {
                $hash = password_hash($password,PASSWORD_DEFAULT);
            }
            $token = bin2hex(random_bytes(32));
            $this->db->query('INSERT OR REPLACE INTO email_tokens(email,kind,digest,expires,issued,name,password) VALUES(?,?,?,?,?,?,?)',
                [$email,$kind,hash('sha256',$token),time()+($kind==='verify'?86400:3600),time(),$name,$hash]);
            return $token;
        });
        if ($token !== null) {
            try {
                ($this->deliver)($email,$kind,$token);
            } catch (\RuntimeException $error) {
                $this->db->query('UPDATE email_tokens SET issued=0 WHERE digest=?',[hash('sha256',$token)]);
                throw new DomainException('Der Mailversand ist gerade nicht verfügbar. Versuch es erneut.',0,$error);
            }
        }
        return null;
    }

    public function confirmProvider(string $subject,string $name,string $email): void
    {
        $email = strtolower($email);
        $kind = 'facebook:'.$subject;
        $token = bin2hex(random_bytes(32));
        $sent = $this->db->query('INSERT INTO email_tokens(email,kind,digest,expires,issued,name) VALUES(?,?,?,?,?,?)
            ON CONFLICT(email,kind) DO UPDATE SET digest=excluded.digest,expires=excluded.expires,issued=excluded.issued,name=excluded.name
            WHERE email_tokens.issued<=excluded.issued-60',[$email,$kind,hash('sha256',$token),time()+86400,time(),$name])->rowCount();
        if ($sent > 0) {
            ($this->deliver)($email,'verify',$token);
        }
    }

    private static function validatePassword(string $password): void
    {
        if (preg_match('/^.{8,}$/usD',$password) !== 1 || strlen($password)>72 || str_contains($password,"\0")) {
            throw new DomainException('Das Passwort braucht mindestens 8 Zeichen und darf höchstens 72 Bytes lang sein.');
        }
    }

    private function login(string $email,string $password): string
    {
        $now = time();
        $this->db->query('DELETE FROM login_attempts WHERE started<?',[$now-900]);
        $this->db->query('INSERT INTO login_attempts VALUES(?,?,1) ON CONFLICT(email) DO UPDATE SET attempts=attempts+1',[$email,$now]);
        $count = $this->db->query('SELECT attempts FROM login_attempts WHERE email=?',[$email])->fetchColumn();
        $row = $this->db->query('SELECT account,password FROM email_accounts WHERE email=?',[$email])->fetch(\PDO::FETCH_ASSOC);
        if (!is_int($count) || $count>10 || !is_array($row) || !is_string($row['password']) || !is_int($row['account'])
            || strlen($password)>72 || str_contains($password,"\0") || !password_verify($password,$row['password'])) {
            throw new DomainException('Anmeldung fehlgeschlagen. Prüfe deine Angaben oder versuche es später erneut.');
        }
        $this->db->query('DELETE FROM login_attempts WHERE email=?',[$email]);
        return $this->db->session($row['account']);
    }

    private function consume(string $kind,string $token,string $password): ?string
    {
        return $this->db->write(function () use ($kind,$token,$password): ?string {
            $digest = hash('sha256',$token);
            $row = $this->db->query("SELECT email,name,password,kind FROM email_tokens WHERE digest=? AND (kind=? OR (?='verify' AND kind LIKE 'facebook:%')) AND expires>?",[$digest,$kind,$kind,time()])->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row) || !is_string($row['email']) || !is_string($row['name'])) {
                throw new DomainException('Dieser Link ist abgelaufen oder wurde bereits verwendet.');
            }
            $email = $row['email'];
            $this->db->query('DELETE FROM email_tokens WHERE digest=?',[$digest]);
            if (is_string($row['kind']) && str_starts_with($row['kind'],'facebook:')) {
                return $this->db->providerSession('facebook',substr($row['kind'],9),$row['name'],$email);
            }
            $id = $this->db->query('SELECT account FROM email_accounts WHERE email=?',[$email])->fetchColumn();
            if ($kind === 'verify') {
                if (is_int($id) || !is_string($row['password'])) {
                    return null;
                }
                $this->db->query("INSERT INTO accounts(social_provider,social_subject,name) VALUES('password',?,?)",[$email,$row['name']]);
                $id = $this->db->query('SELECT last_insert_rowid()')->fetchColumn();
                if (!is_int($id)) {
                    throw new \RuntimeException('Kontonummer fehlt.');
                }
                $this->db->query('INSERT INTO email_accounts VALUES(?,?,?)',[$email,$id,$row['password']]);
            } elseif (is_int($id)) {
                $this->db->query('UPDATE email_accounts SET password=? WHERE account=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
                $this->db->query('DELETE FROM sessions WHERE account=?',[$id]);
                $this->db->query('DELETE FROM login_attempts WHERE email=?',[$email]);
            }
            return is_int($id) ? $this->db->session($id) : null;
        });
    }
}
