<?php
session_start();
require __DIR__ . '/auth.php';
require_once __DIR__ . '/experimental-feats/fuzzy-checker.php';
requireTeacher('assignment');
require_once dirname(__DIR__) . '/hum_conn_no_login.php';

$error = '';
$quizId = intval($_POST['quizId'] ?? $_SESSION['quizId'] ?? 0);
$classroomId = intval($_SESSION['classroomId'] ?? 0);
$quizData = [];
$userId = $_SESSION['user_id'];
$attemptData = [];

if ($quizId <= 0 ) {
    $error = 'No quiz selected. Try again.';
} else if ($classroomId <= 0 ) {
    $error = 'No classroom selected. Try again.';
} else {
    $_SESSION['quizId'] = $quizId;
    $databaseConnection = hum_conn_no_login();

    $quizSql = '
        SELECT "TITLE", "DUE_AT", "POINTS_POSSIBLE", "ATTEMPTS_ALLOWED"
        FROM "QUIZ"
        WHERE "QUIZ_ID" = :quiz_id
        ORDER BY "DUE_AT"
    ';
    $quizStatement = oci_parse($databaseConnection, $quizSql);
    oci_bind_by_name($quizStatement, ':quiz_id', $quizId);

    if (!oci_execute($quizStatement)) {
        $error = 'Unable to load the quiz.';
    } else {
        $quiz = oci_fetch_assoc($quizStatement);

        if ($quiz === false) {
            $error = 'Quiz not found.';
        } else {
            $quizData = [
                'title' => $quiz['TITLE'],
                'dueAt' => $quiz['DUE_AT'],
                'maxPoints' => $quiz['POINTS_POSSIBLE'],
                'maxAttempts' => $quiz['ATTEMPTS_ALLOWED']
            ];
        }
    }
    oci_free_statement($quizStatement);

    if($error === '') {
        $attemptSql = '
            SELECT u.FIRST_NAME, u.USER_ID, COUNT(q.USER_ID) ATTEMPTS, MAX(q.SCORE) HIGHEST_SCORE
            FROM CLASSROOM_MEMBERSHIP
            LEFT JOIN APP_USER u ON u.USER_ID = CLASSROOM_MEMBERSHIP.USER_ID
            LEFT JOIN QUIZ_ATTEMPT q ON q.USER_ID = u.USER_ID
            AND q.QUIZ_ID = :quiz_id
            WHERE CLASSROOM_ID = :classroom_id
            AND CLASSROOM_MEMBERSHIP.ROLE = \'student\'
            GROUP BY u.FIRST_NAME, u.USER_ID
            ORDER BY HIGHEST_SCORE DESC NULLS LAST
        ';
        $attemptStatement = oci_parse($databaseConnection, $attemptSql);
        oci_bind_by_name($attemptStatement, ':quiz_id', $quizId);
        oci_bind_by_name($attemptStatement, ':classroom_id', $classroomId);

        if(!oci_execute($attemptStatement)) {
            $error = 'Unable to count attempts from students.';
        } else {
            while ($data = oci_fetch_assoc($attemptStatement)) {
                $attemptData[] = [
                    'firstName' => $data['FIRST_NAME'],
                    'userId' => $data['USER_ID'],
                    'attempts' => $data['ATTEMPTS'],
                    'score' => $data['HIGHEST_SCORE']
                ];
            }
        }
        oci_free_statement($attemptStatement);
    }

    oci_close($databaseConnection);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>HumGlot</title>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="css/global.css" />
    <link rel="stylesheet" href="css/quiz.css" />
    <style>
        .quiz-with-pdf { display: flex; gap: 1rem; height: calc(100vh - 140px); }
        .pdf-panel { flex: 1; display: flex; flex-direction: column; border: 1px solid #ccc; min-width: 280px; }
        .pdf-panel.hidden { display: none; }
        .pdf-header { display: flex; justify-content: space-between; align-items: center; padding: 0.4rem 0.6rem; background: #f5f5f5; border-bottom: 1px solid #ccc; font-size: 0.9rem; }
        .toggle-btn { padding: 0.2rem 0.6rem; cursor: pointer; }
        .questions-panel { flex: 1; overflow-y: auto; }
        #pdfFrame { flex: 1; border: none; }
    </style>
</head>
<body>
<?php require __DIR__ . '/header.php'; ?>

<form method="get" action="teacher.php">
    <input class="button-secondary" type="submit" value="Go Back" />
</form>

<?php if ($error !== ''): ?>
    <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php elseif (count($quizData) === 0): ?>
    <p>Error loading quiz. Try again.</p>
<?php else: ?>
    <h1><?= htmlspecialchars($quizData['title']) ?></h1>

    <?php if(count($attemptData) > 0) { ?>
    <div class="attempts-list">
        <ul>
            <?php foreach($attemptData as $attempt) { ?>
            <li>
                <?= htmlspecialchars($attempt['firstName']) ?>: 
                <?php if($attempt['attempts'] <= 0) { ?>
                    Unattempted
                <?php } else { ?>
                    <?= htmlspecialchars($attempt['score']) ?>/<?= htmlspecialchars($quizData['maxPoints']) ?> (<?= intval((floatval($attempt['score']) / floatval($quizData['maxPoints'])) * 100) ?>%)
                <?php } ?>
            </li>
            <?php } ?>
        </ul>
    </div>
    <?php } else { ?>
        <p>No quiz data found.</p>
    <?php } ?>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
</body>
</html>
