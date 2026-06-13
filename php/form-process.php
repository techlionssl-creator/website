<?php
/* ==========================================================================
   Contact form handler — validates input and sends it to the Techlion SL
   inbox over Gmail SMTP (SSL, authenticated). No external libraries needed.
   Returns the literal text "success" on success, or an error message that
   the front-end (js/contact-form-script.js) displays to the user.
   ========================================================================== */

header('Content-Type: text/plain; charset=utf-8');

$config = require __DIR__ . '/mail-config.php';

/* ---------- 1. Collect & validate input ---------- */
$errorMSG = "";

$name        = trim($_POST['name']        ?? '');
$email       = trim($_POST['email']       ?? '');
$msg_subject = trim($_POST['msg_subject'] ?? '');
$message     = trim($_POST['message']     ?? '');

if ($name === '')                                        $errorMSG .= "Name is required. ";
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errorMSG .= "A valid email is required. ";
if ($msg_subject === '')                                 $errorMSG .= "Subject is required. ";
if ($message === '')                                     $errorMSG .= "Message is required. ";

if ($errorMSG !== "") {
    echo $errorMSG;
    exit;
}

/* Strip CR/LF from header-bound fields to prevent header injection */
$clean = function ($v) { return str_replace(["\r", "\n"], ' ', $v); };
$name        = $clean($name);
$email       = $clean($email);
$msg_subject = $clean($msg_subject);

/* ---------- 2. Build the message ---------- */
$subject = "Website enquiry: " . $msg_subject;
$body    =
    "You received a new message from the Techlion SL website contact form:\n\n" .
    "Name:    {$name}\n" .
    "Email:   {$email}\n" .
    "Subject: {$msg_subject}\n\n" .
    "Message:\n{$message}\n";

/* ---------- 3. Send via Gmail SMTP ---------- */
$sent = send_smtp_mail($config, $email, $name, $subject, $body, $error);

if ($sent) {
    echo "success";
} else {
    // Generic message to the visitor; detail goes to the server error log.
    error_log("Contact form SMTP error: " . $error);
    echo "Sorry, the message could not be sent right now. Please email us directly at " . $config['to_email'] . ".";
}

/* ==========================================================================
   Minimal authenticated SMTP-over-SSL client (Gmail: smtp.gmail.com:465).
   Returns true on success; on failure returns false and sets $error.
   ========================================================================== */
function send_smtp_mail(array $cfg, $replyEmail, $replyName, $subject, $body, &$error)
{
    $host = $cfg['smtp_host'];
    $port = (int) $cfg['smtp_port'];
    $user = $cfg['smtp_user'];
    $pass = $cfg['smtp_pass'];

    if ($pass === '' || $pass === 'PASTE_16_CHAR_APP_PASSWORD_HERE') {
        $error = "SMTP app password not configured in mail-config.php";
        return false;
    }

    $transport = ($port === 465 ? 'ssl://' : 'tcp://') . $host;
    $fp = @stream_socket_client($transport . ':' . $port, $errno, $errstr, 30);
    if (!$fp) {
        $error = "Connect failed: $errstr ($errno)";
        return false;
    }
    stream_set_timeout($fp, 30);

    // Helper: read a full multiline SMTP reply and check the expected code.
    $expect = function ($code) use ($fp, &$error) {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            // Last line of a reply has a space (not a dash) after the code.
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        if (strpos($data, (string) $code) !== 0) {
            $error = "Unexpected SMTP reply (wanted $code): " . trim($data);
            return false;
        }
        return true;
    };
    $send = function ($cmd) use ($fp) { fwrite($fp, $cmd . "\r\n"); };

    $host_name = $_SERVER['SERVER_NAME'] ?? 'localhost';

    if (!$expect(220)) { fclose($fp); return false; }
    $send("EHLO {$host_name}");          if (!$expect(250)) { fclose($fp); return false; }
    $send("AUTH LOGIN");                 if (!$expect(334)) { fclose($fp); return false; }
    $send(base64_encode($user));         if (!$expect(334)) { fclose($fp); return false; }
    $send(base64_encode($pass));         if (!$expect(235)) { fclose($fp); return false; }

    $send("MAIL FROM:<{$user}>");        if (!$expect(250)) { fclose($fp); return false; }
    $send("RCPT TO:<{$cfg['to_email']}>"); if (!$expect(250)) { fclose($fp); return false; }
    $send("DATA");                       if (!$expect(354)) { fclose($fp); return false; }

    // Encode display names safely; visitor's address is the Reply-To.
    $fromName  = '=?UTF-8?B?' . base64_encode($cfg['from_name']) . '?=';
    $replyDisp = '=?UTF-8?B?' . base64_encode($replyName) . '?=';
    $encSubj   = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $date      = date('r');

    $headers  = "From: {$fromName} <{$user}>\r\n";
    $headers .= "To: {$cfg['to_name']} <{$cfg['to_email']}>\r\n";
    $headers .= "Reply-To: {$replyDisp} <{$replyEmail}>\r\n";
    $headers .= "Subject: {$encSubj}\r\n";
    $headers .= "Date: {$date}\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $headers .= "Content-Transfer-Encoding: 8bit\r\n";

    // Dot-stuff any line beginning with "." per RFC 5321.
    $bodyOut = preg_replace('/^\./m', '..', $body);

    fwrite($fp, $headers . "\r\n" . $bodyOut . "\r\n.\r\n");
    if (!$expect(250)) { fclose($fp); return false; }

    $send("QUIT");
    fclose($fp);
    return true;
}
