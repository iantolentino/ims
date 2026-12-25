<?php
// The privacy notice. Anyone can read it without signing in. Keep it in step with what the app really stores.
require __DIR__.'/../authentication/common.php';
require __DIR__.'/../backend/logo.php';
$contact = (require __DIR__.'/../config.php')['privacy_contact'] ?? '';
$signedIn = currentUser() !== null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Privacy notice | Inventory Management System</title>
<link rel="icon" type="image/png" href="frontend/favicon.png">
<link rel="stylesheet" href="frontend/auth.css">
</head>
<body>
<main class="document">
  <?= logoImage('logo') ?>
  <article class="card">
    <h1>Privacy notice</h1>
    <p>This system tracks company equipment, supplies and software licenses. To do that, it keeps some information about people who work here.</p>
    <h2>What is kept</h2>
    <ul>
      <li><strong>People who hold equipment:</strong> name, employee number if there is one, and the equipment they have or had.</li>
      <li><strong>People who sign in:</strong> name, username, role, and a scrambled form of the password that cannot be read back.</li>
      <li><strong>History:</strong> who recorded each change, and when.</li>
      <li><strong>Security log:</strong> sign-ins, exports and account changes, with the name, time and internet (IP) address.</li>
      <li><strong>Failed sign-ins:</strong> the username typed and the internet (IP) address, to stop people guessing passwords.</li>
      <li><strong>Error log:</strong> technical details when something goes wrong, which can sometimes include a name.</li>
      <li><strong>People who left:</strong> the last day and the reason, which is Resigned, AWOL or Terminated.</li>
      <li><strong>Notes:</strong> anything staff type about an item, which can include a name.</li>
    </ul>
    <h2>Why it is kept</h2>
    <p>To know who has company property, to get it back when someone leaves, and to protect the system from misuse. This system does not use it for advertising or to make automatic decisions about people.</p>
    <h2>Who can see it</h2>
    <p>Everyone who can sign in sees names, equipment and its history, and can export them. Only super administrators see the security log and why someone left. The company that hosts this system stores the data. This system does not send it to anyone else.</p>
    <h2>How long it is kept</h2>
    <ul>
      <li><strong>Names</strong> stay while a person works here. From one year after they leave, a super administrator can replace the name with “Removed person” in records and history. This is done by hand. The reason for leaving is deleted at the same time.</li>
      <li><strong>Security log</strong> entries are deleted after one year.</li>
      <li><strong>Failed sign-ins</strong> stop counting after 15 minutes, and are deleted at the next sign-in attempt.</li>
      <li><strong>Error log:</strong> kept on the server until someone deletes it by hand.</li>
      <li><strong>Daily backups:</strong> the newest 14 are kept, so a removed name can stay in them until newer ones replace them. A copy made before an update is deleted by the first backup after 14 days.</li>
    </ul>
    <h2>Cookies</h2>
    <p>One cookie keeps you signed in. Your browser also remembers your theme, list filters and when you were last active. There is no advertising or tracking.</p>
    <h2>Your rights</h2>
    <p>Under the Data Privacy Act of 2012 (Republic Act No. 10173), you can ask what is kept about you, get a copy, have mistakes corrected, and object or ask for it to be removed when it is no longer needed. You can also complain to the National Privacy Commission.</p>
    <h2>Who to ask</h2>
    <p><?= $contact !== '' ? 'Contact '.esc($contact).'.' : 'Ask the super administrator of this system at your company.' ?></p>
    <p class="privacy"><a href="<?= $signedIn ? 'settings.php' : 'authentication/login.php' ?>"><?= $signedIn ? 'Back to Settings' : 'Back to sign in' ?></a></p>
  </article>
</main>
</body>
</html>
