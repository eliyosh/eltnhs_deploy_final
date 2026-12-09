<?php
chdir(dirname(__DIR__));

require_once 'includes/functions.php';
require_once 'includes/school_info.php';

$school = schoolInfo();
$requirements = [
    'Incoming (Grade 7 or Grade 11)' => ['PSA Birth Certificate', 'SF 9 / Report Card', 'Certificate of Good Moral Character', '2x2 ID picture'],
    'Transferee'                     => ['PSA Birth Certificate', 'SF 9 / Report Card', 'Certificate of Good Moral Character', 'Certificate of Transfer / SF 10 (Form 137)', '2x2 ID picture'],
    'Returning or Balik-Aral'        => ['PSA Birth Certificate', 'Latest SF 9 / Report Card', '2x2 ID picture'],
];
$steps = [
    ['Go to the Registrar\'s Office', 'Visit the ' . $school['name'] . ' Registrar\'s Office with the learner\'s parent or guardian on a school day.'],
    ['Bring the requirements', 'Bring the original documents and one photocopy of each. Know the learner\'s 12-digit LRN.'],
    ['Fill out the registration', 'The Registrar encodes the learner\'s information and the parent or guardian signs the Data Privacy Consent.'],
    ['Receive the student account', 'Once the learner is enrolled, the Registrar gives a username (the LRN) and a temporary password for the student portal.'],
    ['Guidance interview', 'New students and transferees visit the Guidance Office for an interview to complete their enrollment.'],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>How to Register | ELTNHS</title>
    <link href="../assets/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/style.css" rel="stylesheet">
    <link href="../assets/portal.css" rel="stylesheet">
</head>
<body class="login-page">
    <main class="container login-container" style="max-width: 900px;">
        <section class="card login-panel p-4 p-md-5 w-100">
            <div class="d-flex align-items-center gap-3 mb-4">
                <img src="../assets/school_logo.png" alt="" style="width: 56px; height: 56px;">
                <div>
                    <h1 class="login-school-name mb-0">How to Register</h1>
                    <div class="text-muted"><?= e($school['name']) ?></div>
                </div>
            </div>

            <ol class="list-unstyled mb-4">
                <?php foreach ($steps as $i => [$title, $text]): ?>
                    <li class="d-flex gap-3 mb-3">
                        <span class="badge rounded-pill text-bg-primary align-self-start fs-6"><?= $i + 1 ?></span>
                        <div><strong><?= e($title) ?></strong><div><?= e($text) ?></div></div>
                    </li>
                <?php endforeach; ?>
            </ol>

            <h2 class="h5">Requirements</h2>
            <div class="row g-3 mb-4">
                <?php foreach ($requirements as $category => $documents): ?>
                    <div class="col-md-4">
                        <div class="border rounded p-3 h-100 bg-light">
                            <strong class="d-block mb-2"><?= e($category) ?></strong>
                            <ul class="small mb-0 ps-3">
                                <?php foreach ($documents as $document): ?><li><?= e($document) ?></li><?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="small text-muted">Learners who are already enrolled at ELTNHS do not register again. They log in to the student portal for re-enrollment.</p>

            <a class="btn btn-primary" href="../auth/login.php">Back to Login</a>
        </section>
    </main>
</body>
</html>
