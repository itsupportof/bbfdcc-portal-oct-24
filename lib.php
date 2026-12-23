<?php
/*-------------------v1.0 changes for calender-------------------------*/
// ini_set('display_errors', 0);
// ini_set('display_startup_errors', 0);
// error_reporting(0);

/*--////////////////---------v1.0 changes for calender-----------------*/

//var_dump($_POST);

include "config.php";
global $pdo;

// Web requests need the session so the access checks below can see who is logged in.
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*****************************************
 * ACCESS CONTROL for actions posted to lib.php
 * lib.php is reachable directly over HTTP, so every state-changing action
 * must check the session itself instead of relying on index.php's page checks.
 * ****************************************
 */
/** True when a user is logged in and has finished any forced password change. */
function isLoggedIn(){
    return isset($_SESSION['currentSession']) && $_SESSION['currentSession'] == 1
        && !empty($_SESSION['userid'])
        && empty($_SESSION['must_change_password']);
}
/** True for a logged-in admin. Uses the real role, not the "Preview as" role. */
function isAdminUser(){
    return isLoggedIn() && isset($_SESSION['role']) && $_SESSION['role'] == 1;
}
/** Stop the request with 403 unless the check passed. */
function denyUnless($allowed){
    if (!$allowed) {
        http_response_code(403);
        echo 'Unauthorised access';
        exit();
    }
}

/*****************************************
 * Calling function according to the requirement to speed up
 * ****************************************
 */
$__page = isset($_POST['page']) ? $_POST['page'] : null;
if(isset($_POST['loginProcess'])) {
    loginlogic();
}elseif(isset($_POST['registerationProcess'])){
    registerationlogic();
}elseif(isset($_POST['submitBtnRegister'])){
    getAResetLink();
}elseif(isset($_POST['resetPassEmail'])){
    resetPasword();
}elseif(isset($_POST['changePasswordFirstLogin'])){
    changePasswordFirstLogin();   // checks the session itself
}elseif(isset($_POST['clearNewUsers'])){
    clearNewUsersNotification();  // checks for admin itself
}elseif($__page=='addNewResource'){
    denyUnless(isAdminUser());
    addNewResource();
}elseif($__page=='updateResource'){
    denyUnless(isAdminUser());
    updateResouce();
}elseif($__page=='addNewUser'){
    denyUnless(isAdminUser());
    addNewUser();
}elseif($__page=='updateUser'){
    denyUnless(isAdminUser());
    updateUser();
}elseif(isset($_POST['updateMeetingNew'])){
    denyUnless(isAdminUser());
    updateMeetingNew();
}elseif(isset($_POST['date']) && isset($_POST['time']) && isset($_POST['agenda'])  && isset($_POST['counter'])){
    denyUnless(isAdminUser());
    addANewMeeting();
}
/*-------------------v1.0 changes for calender-------------------------*/
elseif($__page=='getCalenderDetails'){
    denyUnless(isLoggedIn());
    getCalenderEvents();
}elseif($__page=='addANewEvent'){
    denyUnless(isAdminUser());
    addNewEvent();
}elseif($__page=='updateEvent'){
    denyUnless(isAdminUser());
    updateEvent();
}
/*--////////////////---------v1.0 changes for calender-----------------*/

/*****************************************
 * PASSWORD HELPERS
 * Modern password hashing (bcrypt) with transparent, backward-compatible
 * migration of legacy MD5 hashes. Existing users keep working and are
 * upgraded to bcrypt automatically the next time they log in.
 * ****************************************
 */
function hashPassword($plain) {
    return password_hash((string)$plain, PASSWORD_DEFAULT);
}

/**
 * Format a database datetime (stored by MySQL NOW() in the server's Perth/AWST
 * timezone) as Melbourne local time. Melbourne DST (AEST/AEDT) is handled
 * automatically. Returns '' for empty input.
 */
function fmtMelbourne($dt, $withTz = true) {
    if (empty($dt) || $dt === '0000-00-00 00:00:00') {
        return '';
    }
    try {
        $d = new DateTime($dt, new DateTimeZone('Australia/Perth'));
        $d->setTimezone(new DateTimeZone('Australia/Melbourne'));
        return $d->format($withTz ? 'd M Y, g:i A T' : 'd M Y, g:i A');
    } catch (Exception $e) {
        return $dt;
    }
}

/**
 * Validate a plaintext password against the portal's password policy.
 * Returns an empty string when valid, or a human-readable error message.
 * Keep the rules in sync with the client-side checks on the register /
 * reset-password pages.
 */
function validatePassword($pw){
    $pw = (string)$pw;
    if (strlen($pw) < 8)                return "Password must be at least 8 characters long.";
    if (strlen($pw) > 72)              return "Password must be at most 72 characters long.";
    if (!preg_match('/[A-Z]/', $pw))   return "Password must include at least one uppercase letter (A-Z).";
    if (!preg_match('/[a-z]/', $pw))   return "Password must include at least one lowercase letter (a-z).";
    if (!preg_match('/[0-9]/', $pw))   return "Password must include at least one number (0-9).";
    if (!preg_match('/[^A-Za-z0-9]/', $pw)) return "Password must include at least one special character (e.g. !@#\$%).";
    return "";
}

/**
 * Generate a random temporary password that satisfies validatePassword().
 * Ambiguous characters (0/O, 1/l/I) are omitted for readability.
 */
function generateTempPassword($length = 12){
    $upper   = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower   = 'abcdefghijkmnpqrstuvwxyz';
    $digits  = '23456789';
    $special = '!@#%*?';
    $all = $upper . $lower . $digits . $special;
    // Guarantee at least one of each required class.
    $pw  = $upper[random_int(0, strlen($upper) - 1)];
    $pw .= $lower[random_int(0, strlen($lower) - 1)];
    $pw .= $digits[random_int(0, strlen($digits) - 1)];
    $pw .= $special[random_int(0, strlen($special) - 1)];
    for ($i = strlen($pw); $i < $length; $i++) {
        $pw .= $all[random_int(0, strlen($all) - 1)];
    }
    return str_shuffle($pw);
}

/** Map a CSV role value ("Educator/Assistant", "Parent", "Admin", or 1/2/3) to its id, or null. */
function mapRoleName($raw){
    $r = strtolower(trim($raw));
    if ($r === '2' || strpos($r, 'educator') !== false || strpos($r, 'assistant') !== false) return 2;
    if ($r === '3' || strpos($r, 'parent') !== false) return 3;
    if ($r === '1' || strpos($r, 'admin') !== false) return 1;
    return null;
}

/**
 * Send an HTML email. Uses authenticated SMTP when configured (config.local.php),
 * otherwise falls back to PHP mail(). Returns true on success.
 */
function sendMail($to, $subject, $htmlBody){
    if (defined('SMTP_HOST') && SMTP_HOST !== '' && defined('SMTP_USER') && SMTP_USER !== '' && defined('SMTP_PASS') && SMTP_PASS !== '') {
        if (smtpSend($to, $subject, $htmlBody)) {
            return true;
        }
        error_log('sendMail: SMTP send failed, falling back to mail() for ' . $to);
    }
    $fromEmail = defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : 'noreply@brightbeginningsfdcc.com.au';
    $fromName  = defined('MAIL_FROM_NAME')  ? MAIL_FROM_NAME  : 'Bright Beginnings Family Day Care';
    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type: text/html; charset=UTF-8\r\n";
    $headers .= "From: " . $fromName . " <" . $fromEmail . ">\r\n";
    // Set the envelope sender (Return-Path) to a real domain address so the mail
    // server does not treat this as an "incorrect FROM" send and rate-limit it.
    return @mail($to, $subject, $htmlBody, $headers, '-f' . $fromEmail);
}

/**
 * Minimal authenticated SMTP client (AUTH LOGIN). Supports implicit SSL (port 465)
 * and STARTTLS (port 587). Returns true if the server accepted the message.
 */
function smtpSend($to, $subject, $htmlBody){
    $host      = SMTP_HOST;
    $port      = (int)SMTP_PORT;
    $user      = SMTP_USER;
    $pass      = SMTP_PASS;
    $secure    = strtolower(SMTP_SECURE);
    $fromEmail = MAIL_FROM_EMAIL;
    $fromName  = MAIL_FROM_NAME;

    $transport = ($secure === 'ssl') ? 'ssl://' : '';
    $context = stream_context_create(array('ssl' => array(
        'verify_peer'       => false,
        'verify_peer_name'  => false,
        'allow_self_signed' => true,
    )));
    $errno = 0; $errstr = '';
    $fp = @stream_socket_client($transport . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$fp) { error_log("SMTP connect failed: $errstr ($errno)"); return false; }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp) {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') break; // final line of a (possibly multiline) reply
        }
        return $data;
    };
    $code = function ($resp) { return substr($resp, 0, 3); };
    $send = function ($c) use ($fp) { fwrite($fp, $c . "\r\n"); };

    if ($code($read()) !== '220') { fclose($fp); return false; }
    $send('EHLO ' . $host);
    if ($code($read()) !== '250') {
        $send('HELO ' . $host);
        if ($code($read()) !== '250') { fclose($fp); return false; }
    }
    if ($secure === 'tls') {
        $send('STARTTLS');
        if ($code($read()) !== '220') { fclose($fp); return false; }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { fclose($fp); return false; }
        $send('EHLO ' . $host); $read();
    }
    $send('AUTH LOGIN');
    if ($code($read()) !== '334') { fclose($fp); error_log('SMTP AUTH LOGIN rejected'); return false; }
    $send(base64_encode($user));
    if ($code($read()) !== '334') { fclose($fp); return false; }
    $send(base64_encode($pass));
    if ($code($read()) !== '235') { fclose($fp); error_log('SMTP authentication failed'); return false; }
    $send('MAIL FROM:<' . $fromEmail . '>');
    if ($code($read()) !== '250') { fclose($fp); return false; }
    $send('RCPT TO:<' . $to . '>');
    $rcpt = $code($read());
    if ($rcpt !== '250' && $rcpt !== '251') { fclose($fp); error_log('SMTP RCPT refused for ' . $to); return false; }
    $send('DATA');
    if ($code($read()) !== '354') { fclose($fp); return false; }

    $headers  = 'From: ' . $fromName . ' <' . $fromEmail . ">\r\n";
    $headers .= 'To: <' . $to . ">\r\n";
    $headers .= 'Subject: ' . $subject . "\r\n";
    $headers .= 'MIME-Version: 1.0' . "\r\n";
    $headers .= 'Content-Type: text/html; charset=UTF-8' . "\r\n";
    $headers .= 'Date: ' . date('r') . "\r\n";
    $body = preg_replace('/\r\n|\r|\n/', "\r\n", $htmlBody);
    $body = preg_replace('/^\./m', '..', $body); // dot-stuffing
    fwrite($fp, $headers . "\r\n" . $body . "\r\n.\r\n");
    if ($code($read()) !== '250') { fclose($fp); error_log('SMTP message not accepted'); return false; }
    $send('QUIT'); $read();
    fclose($fp);
    return true;
}

/** Email a newly-created user their temporary credentials (from the no-reply address). */
function sendAccountCreatedEmail($email, $name, $tempPassword){
    $url = "https://www.brightbeginningsfdcc.com.au/portal";
    $subject = "[Bright Beginnings Family Day Care] Your portal account is ready";
    $txt  = '<html><body>';
    $txt .= '<p>Dear ' . htmlspecialchars($name) . ',</p>';
    $txt .= '<p>An account has been created for you on the Bright Beginnings Family Day Care portal.</p>';
    $txt .= '<p>You can sign in with these temporary details:</p>';
    $txt .= '<p><strong>Login page:</strong> <a href="' . $url . '/login.php">' . $url . '/login.php</a><br>';
    $txt .= '<strong>Email:</strong> ' . htmlspecialchars($email) . '<br>';
    $txt .= '<strong>Temporary password:</strong> ' . htmlspecialchars($tempPassword) . '</p>';
    $txt .= '<p>For your security, you will be asked to set your own password the first time you log in. '
          . 'After that, you can start using the portal.</p>';
    $txt .= '<p>Thanks,<br>Bright Beginnings Family Day Care Team</p>';
    $txt .= '</body></html>';
    return sendMail($email, $subject, $txt);
}

/** Email an existing user asking them to set a new password (security refresh). */
function sendPasswordResetNoticeEmail($email, $name){
    $url = "https://www.brightbeginningsfdcc.com.au/portal";
    $subject = "[Bright Beginnings Family Day Care] Please set a new password";
    $txt  = '<html><body>';
    $txt .= '<p>Dear ' . htmlspecialchars($name) . ',</p>';
    $txt .= '<p>As part of a security upgrade to the Bright Beginnings Family Day Care portal, '
          . 'we are asking all users to set a new password.</p>';
    $txt .= '<p><strong>What to do:</strong></p>';
    $txt .= '<ul>';
    $txt .= '<li>Go to the portal login page: <a href="' . $url . '/login.php">' . $url . '/login.php</a></li>';
    $txt .= '<li>Log in as usual &mdash; you will then be prompted to choose a new password.</li>';
    $txt .= '<li>If you are unable to log in, click <strong>&ldquo;Forgot Password&rdquo;</strong> on the login page to reset it.</li>';
    $txt .= '</ul>';
    $txt .= '<p>Your new password must be at least 8 characters and include an uppercase letter, '
          . 'a lowercase letter, a number and a special character.</p>';
    $txt .= '<p>Thanks,<br>Bright Beginnings Family Day Care Team</p>';
    $txt .= '</body></html>';
    return sendMail($email, $subject, $txt);
}

/** Build and send one announcement email. */
function sendAnnouncementEmail($email, $name, $title, $body){
    $subject = "[Bright Beginnings Family Day Care] " . $title;
    $txt  = '<html><body>';
    $txt .= '<p>Dear ' . htmlspecialchars($name !== '' ? $name : 'user') . ',</p>';
    $txt .= '<h2 style="color:#4e73df;">' . htmlspecialchars($title) . '</h2>';
    $txt .= '<div>' . nl2br(htmlspecialchars($body)) . '</div>';
    $txt .= '<hr><p style="font-size:12px;color:#888;">This announcement was sent from the Bright Beginnings Family Day Care portal.</p>';
    $txt .= '</body></html>';
    return sendMail($email, $subject, $txt);
}

/**
 * Send the next batch of queued announcement emails (throttled).
 * Called both by the cron script and the manual "send next batch" button.
 * Returns array('sent'=>, 'failed'=>, 'remaining'=>).
 */
function processAnnouncementQueue($limit = 5){
    global $pdo;
    $result = array('sent' => 0, 'failed' => 0, 'remaining' => 0);
    try {
        $stmt = $pdo->prepare("SELECT ar.id, ar.email, ar.name, ar.attempts, a.title, a.body
                               FROM announcement_recipients ar
                               JOIN announcements a ON a.id = ar.announcement_id
                               WHERE ar.status = 'pending'
                               ORDER BY ar.id ASC
                               LIMIT " . (int)$limit);
        $stmt->execute();
        $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($batch as $r) {
            $ok = sendAnnouncementEmail($r['email'], (string)$r['name'], $r['title'], $r['body']);
            $attempts = (int)$r['attempts'] + 1;
            if ($ok) {
                $status = 'sent';
                $result['sent']++;
            } elseif ($attempts >= 3) {
                $status = 'failed';
                $result['failed']++;
            } else {
                $status = 'pending'; // leave queued for a later retry
                $result['failed']++;
            }
            $pdo->prepare("UPDATE announcement_recipients SET status=:s, attempts=:a, updated_at=NOW() WHERE id=:id")
                ->execute(array('s' => $status, 'a' => $attempts, 'id' => $r['id']));
        }
        $result['remaining'] = (int)$pdo->query("SELECT COUNT(*) FROM announcement_recipients WHERE status='pending'")->fetchColumn();
    } catch (PDOException $e) {
        error_log('processAnnouncementQueue: ' . $e->getMessage());
    }
    return $result;
}

/** Handle the forced first-login password change (posted from the change-password form). */
function changePasswordFirstLogin(){
    global $pdo;
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['currentSession']) || $_SESSION['currentSession'] != 1 || empty($_SESSION['userid'])) {
        echo "Your session has expired. Please log in again.";
        return;
    }
    $plain = isset($_POST['Password']) ? $_POST['Password'] : '';
    $pwError = validatePassword($plain);
    if ($pwError !== "") { echo $pwError; return; }
    try {
        $hash = hashPassword($plain);
        $stmt = $pdo->prepare("UPDATE `user` SET `password` = :p, `must_change_password` = 0 WHERE `id` = :id");
        $stmt->execute(array('p' => $hash, 'id' => $_SESSION['userid']));
        $_SESSION['must_change_password'] = 0;
        echo "Success: Your password has been updated. Redirecting...";
    } catch (PDOException $e) {
        error_log('changePasswordFirstLogin: ' . $e->getMessage());
        echo "A server error occurred. Please try again.";
    }
}

/**
 * Verify a plaintext password against a stored hash.
 * If the stored hash is a legacy 32-char MD5 and matches, it is transparently
 * re-hashed to bcrypt and saved (when $userId is provided).
 */
function verifyUserPassword($plain, $storedHash, $userId = null) {
    global $pdo;
    $plain = (string)$plain;
    $storedHash = (string)$storedHash;
    // Legacy MD5 hashes are exactly 32 hexadecimal characters.
    if (preg_match('/^[a-f0-9]{32}$/i', $storedHash)) {
        if (hash_equals(strtolower($storedHash), md5($plain))) {
            if ($userId !== null) {
                try {
                    $upd = $pdo->prepare("UPDATE `user` SET `password`=:p WHERE `id`=:id");
                    $upd->execute(['p' => hashPassword($plain), 'id' => $userId]);
                } catch (PDOException $e) {
                    // Non-fatal: login still succeeds even if the upgrade write fails.
                }
            }
            return true;
        }
        return false;
    }
    return password_verify($plain, $storedHash);
}

/*****************************************
 * LOGIN LOCKOUT (database-backed)
 * Tracks failed logins per email so an Admin can unlock an account.
 * ****************************************
 */
if (!defined('LOGIN_MAX_ATTEMPTS')) define('LOGIN_MAX_ATTEMPTS', 5);
if (!defined('LOGIN_LOCK_MINUTES')) define('LOGIN_LOCK_MINUTES', 15);

/** Seconds remaining on an account's lock, or 0 if not locked. */
function loginLockRemaining($email){
    global $pdo;
    try {
        $stmt = $pdo->prepare("SELECT lock_until FROM login_attempts WHERE email = :e");
        $stmt->execute(array('e' => $email));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['lock_until'])) {
            $remaining = strtotime($row['lock_until']) - time();
            return $remaining > 0 ? $remaining : 0;
        }
    } catch (PDOException $e) {
        error_log('loginLockRemaining: ' . $e->getMessage());
    }
    return 0;
}

/** Record a failed login attempt and lock the account once the limit is hit. */
function registerFailedLogin($email){
    global $pdo;
    try {
        $stmt = $pdo->prepare("SELECT attempts FROM login_attempts WHERE email = :e");
        $stmt->execute(array('e' => $email));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $attempts = ($row ? (int)$row['attempts'] : 0) + 1;
        if ($attempts >= LOGIN_MAX_ATTEMPTS) {
            $lockUntil = date('Y-m-d H:i:s', time() + LOGIN_LOCK_MINUTES * 60);
            $sql = "INSERT INTO login_attempts (email, attempts, lock_until) VALUES (:e, :a, :l)
                    ON DUPLICATE KEY UPDATE attempts = :a2, lock_until = :l2";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array('e' => $email, 'a' => $attempts, 'l' => $lockUntil, 'a2' => $attempts, 'l2' => $lockUntil));
        } else {
            $sql = "INSERT INTO login_attempts (email, attempts, lock_until) VALUES (:e, :a, NULL)
                    ON DUPLICATE KEY UPDATE attempts = :a2, lock_until = NULL";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array('e' => $email, 'a' => $attempts, 'a2' => $attempts));
        }
    } catch (PDOException $e) {
        error_log('registerFailedLogin: ' . $e->getMessage());
    }
}

/** Clear all failed-attempt / lock state for an account (used on success and by admin unlock). */
function clearLoginAttempts($email){
    global $pdo;
    try {
        $stmt = $pdo->prepare("DELETE FROM login_attempts WHERE email = :e");
        $stmt->execute(array('e' => $email));
    } catch (PDOException $e) {
        error_log('clearLoginAttempts: ' . $e->getMessage());
    }
}

/** Record a successful login: stamp user.last_login and append to login_log. */
function recordLogin($userId, $email, $name, $role){
    global $pdo;
    try {
        $ip = '';
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($parts[0]);
        } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = $_SERVER['REMOTE_ADDR'];
        }
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : '';
        $pdo->prepare("UPDATE `user` SET `last_login` = NOW() WHERE id = :id")
            ->execute(array('id' => $userId));
        $pdo->prepare("INSERT INTO `login_log` (`userid`, `email`, `name`, `role`, `ip`, `user_agent`)
                       VALUES (:uid, :em, :nm, :r, :ip, :ua)")
            ->execute(array('uid' => $userId, 'em' => $email, 'nm' => $name, 'r' => $role, 'ip' => $ip, 'ua' => $ua));
    } catch (PDOException $e) {
        error_log('recordLogin: ' . $e->getMessage());
    }
}

/*****************************************
 * LOGIN LOGIC
 * ****************************************
 */

function loginlogic() {
    //include ("config.php");
    global $pdo;
    //var_dump($_POST);
    //exit(0);
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $msg = "";
    $username = trim($_POST['Email']);
    $password = trim($_POST['Password']);
    if($username != "" && $password != "") {
        // Database-backed brute-force lockout (an admin can clear it).
        $lockRemaining = loginLockRemaining($username);
        if ($lockRemaining > 0) {
            echo "Too many failed login attempts. This account is temporarily locked. "
                ."Please try again in ".ceil($lockRemaining / 60)." minute(s), or contact your administrator to unlock it.";
            return;
        }
        try {
            $query = "select * from `user` where `email`=:username";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('username', $username, PDO::PARAM_STR);
            $stmt->execute();
            $row   = $stmt->fetch(PDO::FETCH_ASSOC);
            // echo var_dump($row);
            if(!empty($row) && verifyUserPassword($password, $row['password'], $row['id'])) {
                if($row['verified']==0){
                    $msg = "Your account is not approved by admin. Please contact your admin to get it approved!";
                }else{
                    $name=$row['first name'].' '.$row['last name'];
                    $userId=$row["id"];
                    if (!isset($_SESSION)) {
                        session_start();
                    }
                    if($row["role"]==1){
                        $newquery = "select newuser from `user` where `newuser`=1";
                        $newstmt = $pdo->prepare($newquery);
                        $newstmt->execute();
                        $newrow   = $newstmt->fetchAll(PDO::FETCH_ASSOC);
                        $newcount = $newstmt->rowCount();
                        $_SESSION['newusers']=$newcount;
                    }
                    $_SESSION['currentSession']=1;
                    $_SESSION['role']=$row["role"];
                    $_SESSION['userid']=$row ["id"];
                    $_SESSION['name']=$name;
                    $_SESSION['must_change_password']=isset($row['must_change_password']) ? (int)$row['must_change_password'] : 0;
                    // Successful login: clear any failed-attempt / lock record and log the login.
                    clearLoginAttempts($username);
                    recordLogin($userId, $username, $name, $row['role']);
                    $msg = "Log in Success!";
                    // var_dump($_SESSION);
                    // exit(0);
                    $URL="/portal?page=home";
                    echo "<script type='text/javascript'>document.location.href='{$URL}';</script>";
                    echo '<META HTTP-EQUIV="refresh" content="0;URL=' . $URL . '">';
                }
            } else {
                // Failed attempt: record it (and lock the account after the limit).
                registerFailedLogin($username);
                $msg = "Invalid username and password!";
            }
        } catch (PDOException $e) {
            error_log('Login error: ' . $e->getMessage());
            $msg = "A server error occurred. Please try again later.";
        }
    } else {
        $msg = "Both fields are required!";
    }
    echo $msg;
}
/*****************************************
 * Register Student
 * ****************************************
 */
function registerationlogic(){
    global  $pdo;
    $FirstName= isset($_POST['FirstName']) ? trim($_POST['FirstName']) : '';
    $LastName = isset($_POST['LastName']) ? trim($_POST['LastName']) : '';
    $Email = isset($_POST['Email']) ? trim($_POST['Email']) : '';
    $Password= isset($_POST['Password']) ? $_POST['Password'] : '';
    // Public sign-up may only request an Educator/Assistant (2) or Parent (3) account.
    // Admin accounts are created only by an admin through addNewUser().
    $role = isset($_POST['Role']) ? (string)$_POST['Role'] : '';
    if ($role !== '2' && $role !== '3') {
        echo "Error: Please select a valid account type.";
        return;
    }
    if ($FirstName === '' || $LastName === '' || !filter_var($Email, FILTER_VALIDATE_EMAIL)) {
        echo "Error: Please enter your name and a valid email address.";
        return;
    }
    $pwError = validatePassword($Password);
    if ($pwError !== "") { echo "Error: " . $pwError; return; }
    $Password=hashPassword($Password);
    // Every self-registered account starts unapproved and waits in Pending Users.
    $verified=0;
    try {
        $query = "select * from `user` where `email`=:username";
        $stmt = $pdo->prepare($query);
        $stmt->bindParam('username', $Email, PDO::PARAM_STR);
        $stmt->execute();
        $count = $stmt->rowCount();
        if ($count==0) {
            $query  = "INSERT INTO `user` ( `first name`, `last name`, `email`, `password`, `role`, `verified`,`newuser`) VALUES (:firstname, :lastname, :email, :password, :role, :verified,1)";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('firstname', $FirstName, PDO::PARAM_STR);
            $stmt->bindParam('lastname', $LastName, PDO::PARAM_STR);
            $stmt->bindParam('email', $Email, PDO::PARAM_STR);
            $stmt->bindParam('password', $Password, PDO::PARAM_STR);
            $stmt->bindParam('role', $role, PDO::PARAM_STR);
            $stmt->bindParam('verified', $verified, PDO::PARAM_STR);
            $stmt->execute();
            echo 'Success: Contact office to approve your request!';
        }else{
            echo 'Error: Email Already Registered!';
        }
    } catch (PDOException $e) {
        error_log('registerationlogic: ' . $e->getMessage());
        echo "Error: A server error occurred. Please try again later.";
    }
}
/*****************************************
 * 'Forgot password'
 * ****************************************
 */
function getAResetLink() {
    global $pdo;
    if( $_POST['email'] != "") {
        try {
            $url="https://www.brightbeginningsfdcc.com.au/portal";
            $query = "select * from `user` where `email`=:username";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('username', $_POST['email'], PDO::PARAM_STR);
            $stmt->execute();
            $row   = $stmt->fetch(PDO::FETCH_ASSOC);
            $count = $stmt->rowCount();
            //echo $count;
            if($count == 1 && !empty($row)) {
                //check if already a record exists
                $query3 = "select * from `passreset` where `email`=:username";
                $stmt3 = $pdo->prepare($query3);
                $stmt3->bindParam('username', $_POST['email'], PDO::PARAM_STR);
                $stmt3->execute();
                $row3   = $stmt3->fetch(PDO::FETCH_ASSOC);
                $count2 = $stmt3->rowCount();
                $tokenId=$row3['id'];
                if($count2 == 0 ) {
                    //token generation
                    $token = bin2hex(random_bytes(50));
                    //get user and insert the details in token table
                    $query2 = "INSERT INTO `passreset`( `userid`, `email`, `token`)VALUES (:userid,:email, :token )";
                    $stmt2 = $pdo->prepare($query2);
                    $stmt2->bindParam('userid', $row['id'], PDO::PARAM_STR);
                    $stmt2->bindParam('email', $_POST['email'], PDO::PARAM_STR);
                    $stmt2->bindParam('token', $token, PDO::PARAM_STR);
                    $stmt2->execute();
                }else{
                    $query4 = "DELETE FROM `passreset` WHERE `id`=:tid";
                    $stmt4 = $pdo->prepare($query4);
                    $stmt4->bindParam('tid', $tokenId, PDO::PARAM_STR);
                    $stmt4->execute();
                    //token generation
                    $token = bin2hex(random_bytes(50));
                    //get user and insert the details in token table
                    $query2 = "INSERT INTO `passreset`( `userid`, `email`, `token`)VALUES (:userid,:email, :token )";
                    $stmt2 = $pdo->prepare($query2);
                    $stmt2->bindParam('userid', $row['id'], PDO::PARAM_STR);
                    $stmt2->bindParam('email', $_POST['email'], PDO::PARAM_STR);
                    $stmt2->bindParam('token', $token, PDO::PARAM_STR);
                    $stmt2->execute();
                }
                //send an email with the reset link
                $to = $_POST['email'];
                $subject = "[Bright Beginnings Family Day Care]Password Reset";
                $txt  = '<html><body>';
                $txt='<p>Dear user,</p>';
                $txt.='<p>Please click on the following link to reset your password.</p>';
                $txt.='<p>-------------------------------------------------------------</p>';
                $txt.='<p><a href="'.$url.'/reset-password.php?key='.$token.'&email='.$_POST['email'].'&action=reset" target="_blank">
                '.$url.'/reset-password.php?key='.$token.'&email='.$_POST['email'].'&action=reset</a></p>';
                $txt.='<p>-------------------------------------------------------------</p>';
                $txt.='<p>Please be sure to copy the entire link into your browser.
The link will expire after 1 day for security reason.</p>';
                $txt.='<p>If you did not request this forgotten password email, no action
is needed, your password will not be reset. However, you may want to log into
your account and change your security password as someone may have guessed it.</p>';
                $txt.='<p>Thanks,</p>';
                $txt.='<p>Bright Beginnings Family Day Care Team</p>';
                $txt .= '</body></html>';

                // Actually send the reset email.
                sendMail($to, $subject, $txt);

                $msg = '<div class="alert alert-success alert-dismissible fade show" role="alert">
                      <strong>Success!</strong> If you supplied a correct email address then an email should have been sent to you.
                    </div>';
                echo $msg;
                header( "refresh:2;url=login.php" );
            }else {
                $msg = '<div class="alert alert-success alert-dismissible fade show" role="alert">
                      <strong>Success!</strong> If you supplied a correct email address then an email should have been sent to you.
                    </div>';
                echo $msg;
                header( "refresh:2;url=login.php" );
            }
        }catch (PDOException $e) {
            echo "Error : ".$e->getMessage();
        }
    }
}
/*****************************************
 * 'Confirm Reset Password'
 * ****************************************
 */
/**
 * Return the password-reset request for this email and token when the token
 * matches and is less than 24 hours old, otherwise null. The age check runs in
 * MySQL so it uses the same clock that stamped the row.
 */
function findValidResetRequest($email, $token){
    global $pdo;
    $email = trim((string)$email);
    $token = trim((string)$token);
    if ($email === '' || $token === '') {
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM `passreset` WHERE `email` = :email AND `timestamp` >= (NOW() - INTERVAL 1 DAY) ORDER BY `id` DESC LIMIT 1");
        $stmt->execute(array('email' => $email));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('findValidResetRequest: ' . $e->getMessage());
        return null;
    }
    if (empty($row) || !hash_equals((string)$row['token'], $token)) {
        return null;
    }
    return $row;
}
function resetPasword(){
    global $pdo;
    $email = isset($_POST['resetPassEmail']) ? trim($_POST['resetPassEmail']) : '';
    $token = isset($_POST['resetToken']) ? trim($_POST['resetToken']) : '';
    // The token must be checked first, before anything else about the account is revealed.
    $resetRow = findValidResetRequest($email, $token);
    if ($resetRow === null) {
        echo "This reset link is invalid or has expired. Please request a new password reset.";
        return;
    }
    $plainPassword = isset($_POST['Password']) ? $_POST['Password'] : '';
    $pwError = validatePassword($plainPassword);
    if ($pwError !== "") { echo $pwError; return; }
    try {
        $stmt2 = $pdo->prepare("SELECT * FROM `user` WHERE `id` = :id AND `email` = :email");
        $stmt2->execute(array('id' => $resetRow['userid'], 'email' => $email));
        $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
        if (empty($row2)) {
            echo "This reset link is invalid or has expired. Please request a new password reset.";
            return;
        }
        if (verifyUserPassword($plainPassword, $row2["password"])) {
            echo "New password cannot be same as old one";
            return;
        }
        $stmt = $pdo->prepare("UPDATE `user` SET `password` = ? WHERE `id` = ?");
        $stmt->execute([hashPassword($plainPassword), $row2['id']]);

        // Reset links are single-use: remove every outstanding token for this email.
        $stmt = $pdo->prepare("DELETE FROM `passreset` WHERE `email` = ?");
        $stmt->execute([$email]);
        echo 'Success: Your password have been reset successfully!';
    } catch (PDOException $e) {
        error_log('resetPasword: ' . $e->getMessage());
        echo "A server error occurred. Please try again later.";
    }
}
/*****************************************
 * 'Notification Bar'
 * ****************************************
 */
/** Clear the "new users" notification: reset the flag in the DB and the session. */
function clearNewUsersNotification(){
    global $pdo;
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['role']) || $_SESSION['role'] != 1) {
        echo 'unauthorised';
        return;
    }
    try {
        $pdo->exec("UPDATE `user` SET `newuser` = 0 WHERE `newuser` = 1");
    } catch (PDOException $e) {
        error_log('clearNewUsersNotification: ' . $e->getMessage());
    }
    $_SESSION['newusers'] = 0;
    echo 'ok';
}
function notificationBar(){
?>
<li class="nav-item dropdown no-arrow mx-1">
                            <a class="nav-link dropdown-toggle" href="#" id="alertsDropdown" role="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="true">
                                <i class="fas fa-bell fa-fw"></i>
                                <?php if(!empty($_SESSION['newusers'])){?>
                                <!-- Counter - Alerts -->
                                <span class="badge badge-danger badge-counter"><?php echo  $_SESSION['newusers'];?></span>
                                <?php }  ?>
                            </a>
                            <!-- Dropdown - Alerts -->
                            <div class="dropdown-list dropdown-menu dropdown-menu-right shadow animated--grow-in" aria-labelledby="alertsDropdown">
                                <h6 class="dropdown-header">
                                    Alerts Center
                                </h6>
                                <?php if(!empty($_SESSION['newusers'])){?>
                                <a class="dropdown-item d-flex align-items-center" href="./?page=pendingUsers">
                                    <div class="mr-3">
                                        <div class="icon-circle bg-success">
                                            <i class="fas fa-user text-white"></i>
                                        </div>
                                    </div>
                                    <div>
                                    <?php echo  $_SESSION['newusers'];?> New Users are still pending!
                                    </div>
                                </a>
                                <?php
                                }else{
                                    ?>
                                    <a class="dropdown-item d-flex align-items-center" href="#">
                                    <div class="mr-3">
                                        <div class="icon-circle bg-success">
                                            <i class="fas fa-check text-white"></i>
                                        </div>
                                    </div>
                                    <div>
                                    You're caught up with everything!
                                    </div>
                                </a>

                                <?php
                                }
                                ?>
                            </div>
                    </li>
<script type="text/javascript">
    // Clicking the bell clears the "new users" badge (once) for good.
    $(function(){
        $('#alertsDropdown').on('click', function(){
            var badge = $(this).find('.badge-counter');
            if (badge.length){
                badge.remove();
                $.post('lib.php', { clearNewUsers: 1 });
            }
        });
    });
</script>
<?php
}
/*****************************************
 * 'User Option'
 * ****************************************
 */
function userOption(){
    $a=' 
    <li class="nav-item dropdown no-arrow">
                            <a class="nav-link dropdown-toggle" href="#" id="userDropdown" role="button"
                                data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                <span class="mr-2 d-none d-lg-inline text-gray-600 small">';
    $b='<img class="img-profile rounded-circle"
                                    src="img/undraw_profile.svg">
                            </a>
                            <!-- Dropdown - User Information -->
                           <div class="dropdown-menu dropdown-menu-right shadow animated--grow-in"
                                aria-labelledby="userDropdown">
                                <!--<a class="dropdown-item" href="#">
                                    <i class="fas fa-user fa-sm fa-fw mr-2 text-gray-400"></i>
                                    Profile
                                </a>
                                <a class="dropdown-item" href="#">
                                    <i class="fas fa-cogs fa-sm fa-fw mr-2 text-gray-400"></i>
                                    Settings
                                </a>
                                <a class="dropdown-item" href="#">
                                    <i class="fas fa-list fa-sm fa-fw mr-2 text-gray-400"></i>
                                    Activity Log
                                </a>
                                -->
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item" href="?page=logout" data-toggle="modal" data-target="#logoutModal">
                                    <i class="fas fa-sign-out-alt fa-sm fa-fw mr-2 text-gray-400"></i>
                                    Logout
                                </a>
                            </div>
                        </li>';


    return $a.' '.$_SESSION['name'].' '.$b;
}
/*****************************************
 * 'Admin preview (View as role)'
 * Lets an Admin (role 1) temporarily view the portal as an
 * Educator/Assistant (2) or Parent (3) without changing their account.
 * ****************************************
 */
function effectiveRole(){
    if (isset($_SESSION['role']) && $_SESSION['role'] == 1
        && isset($_SESSION['view_as'])
        && in_array((string)$_SESSION['view_as'], array('2','3'), true)) {
        return (int)$_SESSION['view_as'];
    }
    return isset($_SESSION['role']) ? $_SESSION['role'] : null;
}
function isPreviewing(){
    return isset($_SESSION['role']) && $_SESSION['role'] == 1
        && isset($_SESSION['view_as'])
        && in_array((string)$_SESSION['view_as'], array('2','3'), true);
}
function previewRoleName(){
    if (!isPreviewing()) return '';
    return ($_SESSION['view_as'] == '2') ? 'Educator/Assistant' : 'Parent';
}
// Topbar entry point (Admin only, shown when not already previewing).
function previewMenu(){
    if (!isset($_SESSION['role']) || $_SESSION['role'] != 1 || isPreviewing()) return;
    ?>
    <li class="nav-item dropdown no-arrow mx-1">
        <a class="nav-link dropdown-toggle" href="#" id="previewDropdown" role="button"
           data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
            <i class="fas fa-eye fa-fw"></i>
            <span class="d-none d-lg-inline text-gray-600 small">Preview as</span>
        </a>
        <div class="dropdown-menu dropdown-menu-right shadow animated--grow-in" aria-labelledby="previewDropdown">
            <h6 class="dropdown-header">View the portal as:</h6>
            <a class="dropdown-item" href="index.php?viewas=2">
                <i class="fas fa-chalkboard-teacher fa-sm fa-fw mr-2 text-gray-400"></i> Educator/Assistant
            </a>
            <a class="dropdown-item" href="index.php?viewas=3">
                <i class="fas fa-user-friends fa-sm fa-fw mr-2 text-gray-400"></i> Parent
            </a>
        </div>
    </li>
    <?php
}
// Full-width banner shown while previewing, with an exit control.
function previewBanner(){
    if (!isPreviewing()) return;
    $as = previewRoleName();
    ?>
    <div class="alert alert-warning d-flex justify-content-between align-items-center mb-4" role="alert"
         style="border-left:4px solid #f6c23e;">
        <span><i class="fas fa-eye mr-2"></i> You are previewing the portal as
            <strong><?php echo $as; ?></strong> &mdash; this is what they see.</span>
        <a href="index.php?viewas=exit" class="btn btn-sm btn-warning">
            <i class="fas fa-times mr-1"></i> Exit preview
        </a>
    </div>
    <?php
}
/*****************************************
 * 'Get all resources'
 * ****************************************
 */
function getAllResources(){
    global $pdo;
    try {
        $query = "select * from `Resources` order by `rid` desc";
        $stmt = $pdo->prepare($query);
        $stmt->execute();
        $row   = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        echo "Error : ".$e->getMessage();
    }
    return $row;
}
function getResourceTitleBySource($source){
    global $pdo;
    try {
        $stmt = $pdo->prepare("select `title` from `Resources` where `source` = :source order by `rid` desc limit 1");
        $stmt->execute(array('source' => $source));
        $title = $stmt->fetchColumn();
        return $title === false ? '' : $title;
    } catch (PDOException $e) {
        return '';
    }
}
/*****************************************
 * Link Generation
 * ****************************************
 */
function linkGeneration($title,$source){
    $var1='<div class="col-xl-3 col-md-6 mb-4">
                            <div class="card border-left-primary shadow h-100 py-2">
                            <a href="'.$source.'" target="_blank">
                                <div class="card-body">
                                    <div class="row no-gutters align-items-center">
                                        <div class="col mr-2">
                                            <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">
                                                Link</div>
                                            <div class="h5 mb-0 font-weight-bold text-gray-800">';

    $var2='</div>
                                        </div>
                                        <div class="col-auto">
                                            ';
    $var3='<i class="fas fa-link fa-2x text-gray-300"></i>
                                        </div>
                                    </div>
                                </div>
                                </a>
                            </div>
                        </div>
                            ';
    $link=$var1.$title.$var2.$var3;
    return $link;
}
/*****************************************
 * 'File Generation'
 * ****************************************
 */
function fileGeneration($title,$version,$source,$category){
    $var1='<div class="col-xl-3 col-md-6 mb-4">
                            <div class="card border-left-primary shadow h-100 py-2">
                            <a href="?page=viewResource&source=home&res='.$source.'" target="_blank">
                                <div class="card-body">
                                    <div class="row no-gutters align-items-center">
                                        <div class="col mr-2">
                                            <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">
                                                Resource</div>
                                            <div class="h5 mb-0 font-weight-bold text-gray-800">';
    $var2=' Version(';

    $var3=') <br>
                                        <h6><b>Category:</b> ';

    $var='</h6></div>
                                        </div>
                                        <div class="col-auto">
                                            ';
    $var4='<i class="fas fa-file fa-2x text-gray-300"></i>
                                            <br>
                                            
                                            ';
    $var5=' </div>
                                    </div>
                                </div>
                            </div>
                            </a>
                        </div>';
    $file=$var1.$title.$var2.$version.$var3.$category.$var.$var4.$var5;
    return $file;
}

/*****************************************
 * 'Add New Resource'
 * ****************************************
 */
/**
 * Save an uploaded resource file as a PDF under a server-chosen name.
 * Returns the stored path relative to books/ (e.g. "resources/1797994711.pdf"),
 * or null when the upload failed or the file is not a real PDF.
 * The original file name is never used, so nothing but .pdf can be written.
 */
function storeUploadedPdf($field){
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field])
        || $_FILES[$field]['error'] !== UPLOAD_ERR_OK
        || !is_uploaded_file($_FILES[$field]['tmp_name'])) {
        return null;
    }
    $tmp = $_FILES[$field]['tmp_name'];
    // A real PDF starts with "%PDF-"; also check the detected type when fileinfo is available.
    $fh = fopen($tmp, 'rb');
    $magic = $fh ? fread($fh, 5) : '';
    if ($fh) { fclose($fh); }
    if ($magic !== '%PDF-') {
        return null;
    }
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $fi ? finfo_file($fi, $tmp) : '';
        if ($fi) { finfo_close($fi); }
        if ($mime !== '' && $mime !== 'application/pdf') {
            return null;
        }
    }
    $dir = __DIR__ . '/books/resources/';
    $name = time() . '.pdf';
    while (file_exists($dir . $name)) {
        $name = time() . '_' . bin2hex(random_bytes(3)) . '.pdf';
    }
    if (!move_uploaded_file($tmp, $dir . $name)) {
        return null;
    }
    return 'resources/' . $name;
}
/** Delete a stored resource file, but only if it really is inside books/resources/. */
function deleteStoredResourceFile($source){
    $base = realpath(__DIR__ . '/books/resources');
    $path = realpath(__DIR__ . '/books/' . $source);
    if ($base !== false && $path !== false && is_file($path)
        && strpos($path, $base . DIRECTORY_SEPARATOR) === 0) {
        unlink($path);
    }
}
function addNewResource(){
    global $pdo;
    $category= $_POST ["category"];
    //var_dump($_POST);
    $role=$_POST['addResourceRole'];
    if(isset($_FILES['resource'])){
        $title=$_POST['resTitle'];
        $version= $_POST['version'];
        $type="file";
        $source = storeUploadedPdf('resource');
        if ($source === null) {
            echo "Error: The file could not be uploaded. Please choose a valid PDF file.";
            return;
        }
    }else{
        $title=$_POST['resTitle'];
        $version= "N/A";
        $type="link";
        $source=$_POST['resource'];
    }
    try {
        $query  = "INSERT INTO `Resources`( `title`, `category`, `version`, `type`, `source`,`role`) VALUES (:title,:category, :resversion, :restype, :source,:role)";
        $stmt = $pdo->prepare($query);
        $stmt->bindParam('title', $title, PDO::PARAM_STR);
        $stmt->bindParam('category', $category, PDO::PARAM_STR);
        $stmt->bindParam('resversion', $version, PDO::PARAM_STR);
        $stmt->bindParam('restype', $type, PDO::PARAM_STR);
        $stmt->bindParam('source', $source, PDO::PARAM_STR);
        $stmt->bindParam('role', $role, PDO::PARAM_STR);
        $stmt->execute();
        $response['message'] = 'Form data submitted successfully!';
        header('Location: /portal/?page=addNewResource&message=success');
        exit;
    }catch (Exception $e) {
        echo $e;
    }
}

/*****************************************
 * 'update or Edit a resource'
 * ****************************************
 */
function updateResouce(){
    global $pdo;
    if($_POST["category"]!="nothing"){
        $category=$_POST["category"];
    }
    $id=$_POST["id"];
    $title=$_POST['resTitle'];
    $version= $_POST['version'];
    $type="file";
    $role= $_POST['addResourceRole'];
    // Use the stored path from the database, never a path sent by the browser.
    $current = null;
    try {
        $stmt = $pdo->prepare("SELECT `source` FROM `Resources` WHERE `rid` = :id");
        $stmt->execute(array('id' => $id));
        $current = $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log('updateResouce: ' . $e->getMessage());
    }
    if ($current === false || $current === null) {
        echo "Error: Resource not found.";
        return;
    }
    if(isset($_POST["fileChanged"]) && $_POST["fileChanged"]==1){
        $source = storeUploadedPdf('resource');
        if ($source === null) {
            echo "Error: The file could not be uploaded. Please choose a valid PDF file.";
            return;
        }
        // Remove the old file only after the new one is safely stored.
        deleteStoredResourceFile($current);
    }else{
        $source=$current;
    }
    try {
        if($_POST["category"]!="nothing"){
            $category=$_POST["category"];
            $query =
                    "UPDATE `Resources` SET `title`=:title,`category`=:category,`version`=:resVersion,`type`=:resType,`source`=:resSource,`role`=:assignRole WHERE `rid`=:id";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('title', $title, PDO::PARAM_STR);
            $stmt->bindParam('category', $category, PDO::PARAM_STR);
            $stmt->bindParam('resVersion', $version, PDO::PARAM_STR);
            $stmt->bindParam('resType', $type, PDO::PARAM_STR);
            $stmt->bindParam('resSource', $source, PDO::PARAM_STR);
            $stmt->bindParam('id', $id, PDO::PARAM_STR);
            $stmt->bindParam('assignRole', $role, PDO::PARAM_STR);
            $stmt->execute();

        }else {
            $query =
                    "UPDATE `Resources` SET `title`=:title,`version`=:resVersion,`type`=:resType,`source`=:resSource,`role`=:assignRole WHERE `rid`=:id";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('title', $title, PDO::PARAM_STR);
            $stmt->bindParam('resVersion', $version, PDO::PARAM_STR);
            $stmt->bindParam('resType', $type, PDO::PARAM_STR);
            $stmt->bindParam('resSource', $source, PDO::PARAM_STR);
            $stmt->bindParam('assignRole', $role, PDO::PARAM_STR);
            $stmt->bindParam('id', $id, PDO::PARAM_STR);
            $stmt->execute();
        }
        $URL="/portal?page=editResource&status=edited";
        echo "<script type='text/javascript'>document.location.href='{$URL}';</script>";
        echo '<META HTTP-EQUIV="refresh" content="0;URL=' . $URL . '">';
    }catch (Exception $e) {
        echo $e;
    }
}

/*****************************************
 * 'Add New meeting'
 * ****************************************
 */
function addANewMeeting(){

    echo '<style>
label{
    display: block;
    padding: 20px;
    background: #fff;
    color: #999;
    border-bottom: 2px solid #f0f0f0;
}
</style>';
    
    
    global $pdo;
    $errMsg = '';
    $valid = 1;
    // Get the submitted form data
    $name=$_POST['name'];
    $date = $_POST['date'];
    $time = $_POST['time'];
    $agenda = $_POST['agenda'];
    $counter=$_POST['counter'];

    $newDate = date("Y-m-d", strtotime($date));
    //echo "Date is: ".$newDate."<br/>";
    if(empty($date)){
        $valid = 0;
        $errMsg .= '<br/>Please enter date.';
    }

    if(empty($time)){
        $valid = 0;
        $errMsg .= '<br/>Please enter time.';
    }

    if(empty($agenda)){
        $valid = 0;
        $errMsg .= '<br/>Please enter time.';
    }


    // Check whether submitted data is not empty
    if($valid == 1){
        $target_dir = "books/resources/";
        $uploadOk = 1;
        $fileArray;
        for ($i=0; $i <$_POST['counter'] ; $i++) {
            if(isset($_FILES["file".$i]))
            {
                // Save only a validated PDF under a server-chosen name (see storeUploadedPdf).
                $stored = storeUploadedPdf("file".$i);
                if ($stored === null) {
                    if (isset($_FILES["file".$i]["error"]) && $_FILES["file".$i]["error"] === UPLOAD_ERR_NO_FILE) { continue; }
                    echo "Error: A meeting file could not be uploaded. Please choose a valid PDF file.";
                    return;
                }
                $titleArry["$i"]=$_POST["resname".$i];
                $fileArray["$i"]= $stored;
            }
        }
        //echo 'no of links are:'.$_POST['linkCounter'] ;
        if ($_POST['linkCounter']>1){
            //var_dump($_POST['link1']);
            for ($j=1; $j <$_POST['linkCounter'] ; $j++) {
                //linkTitle
                $linkTitle["$j"]=$_POST['linkTitle'.$j];
                $linksArr["$j"]=$_POST['link'.$j];
            }
        }
    }

    if (isset($linksArr)){
        $links=serialize($linksArr);
    }
    if (isset($fileArray)) {
        $filesArr = serialize($fileArray);
    }
    if (isset($titleArry)) {
        $titleArr=serialize($titleArry);
    }
    if (isset($linkTitle)) {
        $linkTitle=serialize($linkTitle);
    }



    // Include the database config file
    // echo"<br/>";
    // var_dump($filesArr);
    // echo"<br/>";
    // var_dump($titleArr);
    $type="meeting";

    try {
        //echo '<pre>';
        //echo $type;
        //echo '</pre>';
        //
        //echo '<pre>';
        //echo $newDate;
        //echo '</pre>';
        //
        //echo '<pre>';
        //echo $time;
        //echo '</pre>';
        //
        //echo '<pre>';
        //echo $agenda;
        //echo '</pre>';
        //
        //echo '<pre>';
        //echo $filesArr;
        //echo '</pre>';
        //
        //echo '<pre>';
        //echo $titleArr;
        //echo '</pre>';
        //
        echo '<pre>';
        if (isset($links)){
            echo $links;
        }
        echo '</pre>';
        //var_dump($links);
        if (isset($links) && isset($filesArr)){
            $query  = "INSERT INTO `meetings`(`name`,`type`, `date`, `time`, `agenda`, `files`, `titles`, `serializedLinks`,`linksTitle`) VALUES (:name,:mtype,:dateOf,:timeOf, :agenda, :files, :titles, :links,:linksTitle)";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('name', $name, PDO::PARAM_STR);
            $stmt->bindParam('mtype', $type, PDO::PARAM_STR);
            $stmt->bindParam('dateOf', $newDate, PDO::PARAM_STR);
            $stmt->bindParam('timeOf', $time, PDO::PARAM_STR);
            $stmt->bindParam('agenda', $agenda, PDO::PARAM_STR);
            $stmt->bindParam('files', $filesArr, PDO::PARAM_STR);
            $stmt->bindParam('titles', $titleArr, PDO::PARAM_STR);
            $stmt->bindParam('links', $links, PDO::PARAM_STR);
            $stmt->bindParam('linksTitle', $linkTitle, PDO::PARAM_STR);
            $stmt->execute();
            $response['message'] = 'Form data submitted successfully!';
        }elseif (isset($links)){
            $query  = "INSERT INTO `meetings`(`name`,`type`, `date`, `time`, `agenda`, `serializedLinks`,`linksTitle`) VALUES (:name,:mtype,:dateOf,:timeOf, :agenda, :links,:linksTitle)";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('name', $name, PDO::PARAM_STR);
            $stmt->bindParam('mtype', $type, PDO::PARAM_STR);
            $stmt->bindParam('dateOf', $newDate, PDO::PARAM_STR);
            $stmt->bindParam('timeOf', $time, PDO::PARAM_STR);
            $stmt->bindParam('agenda', $agenda, PDO::PARAM_STR);
            $stmt->bindParam('links', $links, PDO::PARAM_STR);
            $stmt->bindParam('linksTitle', $linkTitle, PDO::PARAM_STR);
            $stmt->execute();
            $response['message'] = 'Form data submitted successfully!';
        }elseif (isset($filesArr)){
            $query  = "INSERT INTO `meetings`(`name`,`type`, `date`, `time`, `agenda`, `files`, `titles`) VALUES (:name,:mtype,:dateOf,:timeOf, :agenda, :files, :titles)";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('name', $name, PDO::PARAM_STR);
            $stmt->bindParam('mtype', $type, PDO::PARAM_STR);
            $stmt->bindParam('dateOf', $newDate, PDO::PARAM_STR);
            $stmt->bindParam('timeOf', $time, PDO::PARAM_STR);
            $stmt->bindParam('agenda', $agenda, PDO::PARAM_STR);
            $stmt->bindParam('files', $filesArr, PDO::PARAM_STR);
            $stmt->bindParam('titles', $titleArr, PDO::PARAM_STR);
            $stmt->execute();
            $response['message'] = 'Form data submitted successfully!';
        }else{
            $query  = "INSERT INTO `meetings`(`name`,`type`, `date`, `time`, `agenda`) VALUES (:name,:mtype,:dateOf,:timeOf, :agenda)";
            $stmt = $pdo->prepare($query);
            $stmt->bindParam('name', $name, PDO::PARAM_STR);
            $stmt->bindParam('mtype', $type, PDO::PARAM_STR);
            $stmt->bindParam('dateOf', $newDate, PDO::PARAM_STR);
            $stmt->bindParam('timeOf', $time, PDO::PARAM_STR);
            $stmt->bindParam('agenda', $agenda, PDO::PARAM_STR);
            $stmt->execute();
            $response['message'] = 'Form data submitted successfully!';
        }

    }catch (Exception $e) {
        echo $e;
    }
    $URL="/portal?page=viewMeetings";
    echo "<script type='text/javascript'>document.location.href='{$URL}';</script>";
    echo '<META HTTP-EQUIV="refresh" content="0;URL=' . $URL . '">';
}

/*****************************************
 * update user
 * ****************************************
 */
function updateUser(){
    global $pdo;
    $id= $_POST['userId'];
    $FirstName= $_POST['FirstName'];
    $LastName = $_POST['LastName'];
    $Email = $_POST['Email'];
    $Password= $_POST['Password'];
    $role=$_POST['Role'];



    if($_POST['passwordSetting']=='keep' || $_POST['passwordSetting']=='nothing'){
        $data = [
                'firstname'=>$FirstName,
                'lastname'=>$LastName,
                'email'=>$Email,
                'role'=>$role,
                'id'=>$id
        ];
        $query  = "UPDATE user SET  `first name`= :firstname, `last name`= :lastname, `email`= :email , `role`= :role Where id=:id ";
        $stmt = $pdo->prepare($query);
        $stmt->execute($data);
    }else{
        $pwError = validatePassword($Password);
        if ($pwError !== "") { echo "Error: " . $pwError; return; }
        $Password = hashPassword($Password);
        $data = [
                'firstname'=>$FirstName,
                'lastname'=>$LastName,
                'email'=>$Email,
                'password'=>$Password,
                'role'=>$role,
                'id'=>$id
        ];
        $query  = "UPDATE user SET  `first name`= :firstname, `last name`= :lastname, `email`= :email, `password`= :password, `role`= :role Where id=:id ";
        $stmt = $pdo->prepare($query);
        $stmt->execute($data);
    }



}

/*****************************************
 * add new user
 * ****************************************
 */
function addNewUser(){
    global $pdo;
    $FirstName= $_POST['FirstName'];
    $LastName = $_POST['LastName'];
    $Email = $_POST['Email'];
    $Password= $_POST['Password'];
    $pwError = validatePassword($Password);
    if ($pwError !== "") { echo "Error: " . $pwError; return; }
    $Password=hashPassword($Password);
    $verified=1;
    $role=$_POST['Role'];
    $query = "select * from `user` where `email`=:username";
    $stmt = $pdo->prepare($query);
    $stmt->bindParam('username', $Email, PDO::PARAM_STR);
    $stmt->execute();
    $count = $stmt->rowCount();
    if ($count!=1) {
        /***Insert Query***/
        $query  = "INSERT INTO `user` ( `first name`, `last name`, `email`, `password`, `role`, `verified`) VALUES (:firstname, :lastname, :email, :password, :role, :verified)";
        $stmt = $pdo->prepare($query);
        $stmt->bindParam('firstname', $FirstName, PDO::PARAM_STR);
        $stmt->bindParam('lastname', $LastName, PDO::PARAM_STR);
        $stmt->bindParam('email', $Email, PDO::PARAM_STR);
        $stmt->bindParam('password', $Password, PDO::PARAM_STR);
        $stmt->bindParam('role', $role, PDO::PARAM_STR);
        $stmt->bindParam('verified', $verified, PDO::PARAM_STR);
        $stmt->execute();
        echo 'Success: User Added Successfully!';
    }else{
        echo 'Error: Email Already Registered!';
    }
}

/*****************************************
 * update meeting new
 * ****************************************
 */
function updateMeetingNew(){

    global $pdo;
    $date = $_POST['date'];
    $time = $_POST['time'];
    $agenda = $_POST['agenda'];
    $counter=$_POST['counter'];
    $name=$_POST['name'];
    $target_dir = "books/resources/";
    try{
        $meetingId=$_POST["meetingId"];
        $query = "SELECT * FROM `meetings` where `id`=:id";
        $stmt = $pdo->prepare($query);
        $stmt->bindParam('id', $meetingId, PDO::PARAM_STR);
        $stmt->execute();
        $row   = $stmt->fetch(PDO::FETCH_ASSOC);
        $titles=unserialize($row["titles"]);
        $files=unserialize($row["files"]);
        $links=unserialize($row["links"]);
        $linksTitle=unserialize($row["linksTitle"]);

        $filesCount=count((is_countable($files)?$files:[]));
        $linksCount=count((is_countable($links)?$links:[]));
        $newLinks=[];
    } catch (PDOException $e) {
        echo "Error : ".$e->getMessage();
    }
    $date = $_POST['date'];
    $time = $_POST['time'];
    $agenda = $_POST['agenda'];
    $counter=$_POST['counter'];
    $currentFileLocation=1;
    for ($new=0; $new <= 50; $new++) {

        if(isset($_POST['isItDeleted'.$new]) && $_POST['isItDeleted'.$new]==0){
            if(isset($_POST['isOld'.$new])&& $_POST['isOld'.$new]==1){
                // OLD FILE: File Changed and need to be added.
                if(isset($_FILES['file'.$new]) && $_POST['fileChanged'.$new]==1){

                    //echo 'OLD FILE: File Changed and need to be added. <br>';
                    // Save only a validated PDF under a server-chosen name (see storeUploadedPdf).
                    $stored = storeUploadedPdf("file".$new);
                    if ($stored === null) {
                        if (isset($_FILES["file".$new]["error"]) && $_FILES["file".$new]["error"] === UPLOAD_ERR_NO_FILE) { continue; }
                        echo "Error: A meeting file could not be uploaded. Please choose a valid PDF file.";
                        return;
                    }
                    $titleArry[$currentFileLocation]=$_POST["resname".$new];
                    $fileArray[ $currentFileLocation]= $stored;
                    $currentFileLocation++;
                }
                //OLD FILE: Keep old.
                elseif(!isset($_FILES['file'.$new]) && $_POST['fileChanged'.$new]==1){
                    if(!empty($oldFilesLinks[$new])){
                        $fileArray[$currentFileLocation]=$oldFilesLinks[$new];
                        $titleArry[$currentFileLocation]=$_POST["resname".$new];
                        $currentFileLocation++;
                    }
                }elseif($_POST['fileChanged'.$new]==0){
                    // Keep only files that really belong to this meeting, never a path sent by the browser.
                    if(!empty($_POST['keepResource'.$new]) && is_array($files) && in_array($_POST['keepResource'.$new], $files, true)){
                        //echo $_POST['keepResource'.$new];
                        $fileArray[$currentFileLocation]=$_POST['keepResource'.$new];
                        $titleArry[$currentFileLocation]=$_POST["resname".$new];
                        $currentFileLocation++;
                    }
                }
            }elseif(isset($_FILES['file'.$new]) && !isset($_POST['isOld'.$new]) ){
                if(isset($_FILES['file'.$new])){
                    //echo $new;
                    //echo 'New FILE: File Changed and need to be added. <br>';
                    // Save only a validated PDF under a server-chosen name (see storeUploadedPdf).
                    $stored = storeUploadedPdf("file".$new);
                    if ($stored === null) {
                        if (isset($_FILES["file".$new]["error"]) && $_FILES["file".$new]["error"] === UPLOAD_ERR_NO_FILE) { continue; }
                        echo "Error: A meeting file could not be uploaded. Please choose a valid PDF file.";
                        return;
                    }
                    $titleArry[ $currentFileLocation]=$_POST["resname".$new];
                    $fileArray[ $currentFileLocation]= $stored;
                    $currentFileLocation++;
                }
            }
        }
    }

    for ($j=0; $j <$_POST['linkCounter'] ; $j++) {
        if(isset($_POST['linkTitle'.$j]))
        {
            $linksTitle["$j"]=$_POST['linkTitle'.$j];
            $links["$j"]=$_POST['link'.$j];
            $newLinks[$linksTitle["$j"]]=$_POST['link'.$j];
        }
    }

    $filesArr=serialize($fileArray);
    $titleArr=serialize($titleArry);
    $links=serialize($links);
    $linksTitle=serialize($linksTitle);
    $letsTry=serialize($newLinks);
    $postedDate=$_POST['date'];
    $newDate = date("Y-m-d", strtotime($postedDate));
    $type="meeting";
    try {
        $query  = "UPDATE `meetings` SET `name`=:name2, `type`=:mtype,`date`=:dateOf,`time`=:timeOf,`agenda`=:agenda,`files`=:files,`titles`=:titles,`serializedLinks`=:serializedLinks ,`linksTitle`=:serializedTitles WHERE `id` =:id";
        $stmt = $pdo->prepare($query);
        $stmt->bindParam('id', $meetingId, PDO::PARAM_STR);
        $stmt->bindParam('name2', $_POST['name'], PDO::PARAM_STR);
        $stmt->bindParam('mtype',$type, PDO::PARAM_STR);
        $stmt->bindParam('dateOf',$newDate , PDO::PARAM_STR);
        $stmt->bindParam('timeOf',$time, PDO::PARAM_STR);
        $stmt->bindParam('agenda',$agenda, PDO::PARAM_STR);
        $stmt->bindParam('files',$filesArr, PDO::PARAM_STR);
        $stmt->bindParam('titles',$titleArr, PDO::PARAM_STR);
        $stmt->bindParam('serializedLinks', $letsTry, PDO::PARAM_STR);
        $stmt->bindParam('serializedTitles', $linksTitle, PDO::PARAM_STR);
        $stmt->execute();
        $URL="/portal?page=updatingMeeting&status=edited";
        echo "<script type='text/javascript'>document.location.href='{$URL}';</script>";
        echo '<META HTTP-EQUIV="refresh" content="0;URL=' . $URL . '">';
    }catch (Exception $e) {
        echo $e;
    }
}
/*-------------------v1.0 changes for calender-------------------------*/
function getCalenderEvents(){
    global $pdo;
    $query = "SELECT * FROM `meetings`";
    $stmt = $pdo->prepare($query);
    $stmt->execute();
    $row   = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($row as $value) {
        $newArr[]=array('id'=>$value['id'],'name'=>$value['name'],'description'=>$value['agenda'].'<br><br><a href="?page=viewMeetingDetails&id='.$value['id'].'" target="_blank" class="btn btn-primary">
                                                    <span class="text">View Details</span>
                                                </a>' ,'date'=>$value['date'],'badge'=>'Meeting','type'=>'birthday');
    }
    $query = "SELECT * FROM `events`";
    $stmt = $pdo->prepare($query);
    $stmt->execute();
    $row   = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($row as $value) {
        $newArr[]=array('id'=>$value['id'],'name'=>$value['name'],'description'=>$value['description'] ,'date'=>$value['date'],'badge'=>$value['badge'],'type'=>$value['type']);
    }
    //echo '<pre>';
    //var_dump($newArr);
    //echo '</pre>';
    echo json_encode($newArr);
}
function addNewEvent(){
    global $pdo;
    $name=$_POST['name'];
    $desc=$_POST['desc'];
    $date=$_POST['date'];
    $category=$_POST['category'];
    $query  = "INSERT INTO `events`(`name`, `description`, `badge`, `date`, `type`) VALUES (:name2, :desc2, :badge, :date2, :category)";
    $stmt = $pdo->prepare($query);
    $stmt->bindParam('name2', $name, PDO::PARAM_STR);
    $stmt->bindParam('desc2', $desc, PDO::PARAM_STR);
    $stmt->bindParam('badge', $category, PDO::PARAM_STR);
    $stmt->bindParam('date2', $date, PDO::PARAM_STR);
    $stmt->bindParam('category', $category, PDO::PARAM_STR);
    $stmt->execute();
    echo 'Success: User Added Successfully!';
    //echo json_encode($name.' '.$desc.' '.$date.' '.$category);
}
function updateEvent(){
    global $pdo;
    $id=$_POST['id'];
    $name=$_POST['name'];
    $desc=$_POST['desc'];
    $date=$_POST['date'];
    $category=$_POST['category'];
    echo json_encode($id.' '.$name.' '.$desc.' '.$date.' '.$category);
    //UPDATE `events` SET `id`=[value-1],`name`=[value-2],`description`=[value-3],`badge`=[value-4],`date`=[value-5],`type`=[value-6] WHERE 1
    $query  = "UPDATE `events` SET `name`=:name2,`description`=:desc2,`badge`=:badge,`date`=:date2,`type`=:category Where id=:id";
    $stmt = $pdo->prepare($query);
    $stmt->bindParam('name2', $name, PDO::PARAM_STR);
    $stmt->bindParam('desc2', $desc, PDO::PARAM_STR);
    $stmt->bindParam('badge', $category, PDO::PARAM_STR);
    $stmt->bindParam('date2', $date, PDO::PARAM_STR);
    $stmt->bindParam('category', $category, PDO::PARAM_STR);
    $stmt->bindParam('id', $id, PDO::PARAM_STR);
    $stmt->execute();
    $URL="?page=editOrDeleteEvents&status=edited";
    echo "<script type='text/javascript'>document.location.href='{$URL}';</script>";
    echo '<META HTTP-EQUIV="refresh" content="0;URL=' . $URL . '">';

}
/*--////////////////---------v1.0 changes for calender-----------------*/
?>