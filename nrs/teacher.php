<?php
    session_start();
    require __DIR__ . '/auth.php';
    requireTeacher('dashboard');
    require_once dirname(__DIR__) . '/hum_conn_no_login.php';

    // Must run before the session value is read below (header.php is included too late)
    if(isset($_POST['classroomId'])) {
        $_SESSION['classroomId'] = intval($_POST['classroomId']);
    }

    // No classroom selected yet: default to the user's first one
    if(!isset($_SESSION['classroomId'])) {
        $firstConnection = hum_conn_no_login();
        $firstStatement = oci_parse($firstConnection, '
            SELECT MIN("CLASSROOM_ID") AS "CLASSROOM_ID"
            FROM "CLASSROOM_MEMBERSHIP"
            WHERE "USER_ID" = :user_id
        ');
        $firstUserId = $_SESSION['user_id'];
        oci_bind_by_name($firstStatement, ':user_id', $firstUserId);
        if (oci_execute($firstStatement)) {
            $firstRow = oci_fetch_assoc($firstStatement);
            if ($firstRow && $firstRow['CLASSROOM_ID'] !== null) {
                $_SESSION['classroomId'] = intval($firstRow['CLASSROOM_ID']);
            }
        }
        oci_free_statement($firstStatement);
        oci_close($firstConnection);
    }

    $classroomId = intval($_SESSION['classroomId'] ?? -1);
    $classroom = null;
    $assignments = [];
    $drills = [];
    $error = '';
    $isTeacher = !empty($_SESSION['teacher']);
    $members = [];
    $removeMember = htmlspecialchars($_POST['removeMember'] ?? '');
    $addMember = htmlspecialchars($_POST['addMember'] ?? '');
    $stats = [
        'numStudents' => 0,
        'quizStats' => [],
        'overallAvg' => 0,
        'studentsWithAttempts' => 0
    ];

    if ($classroomId <= 0) {
        $error = 'Classroom not found.';
    } else {
        $databaseConnection = hum_conn_no_login();
        $classroomSql = '
            SELECT c."CLASSROOM_NAME"
            FROM "CLASSROOM" c
            JOIN "CLASSROOM_MEMBERSHIP" m
            ON m."CLASSROOM_ID" = c."CLASSROOM_ID"
            WHERE c."CLASSROOM_ID" = :classroom_id
            AND m."USER_ID" = :user_id
        ';
        $classroomStatement = oci_parse($databaseConnection, $classroomSql);
        $userId = $_SESSION['user_id'];
        oci_bind_by_name($classroomStatement, ':classroom_id', $classroomId);
        oci_bind_by_name($classroomStatement, ':user_id', $userId);

        if (!oci_execute($classroomStatement)) {
            $error = 'Unable to load the classroom.';
        } else {
            $classroom = oci_fetch_assoc($classroomStatement);
            if ($classroom === false) {
                $error = 'Classroom not found.';
            } else {
                // Quizzes
                $assignmentsSQL = '
                    SELECT QUIZ.QUIZ_ID, QUIZ.TITLE, QUIZ.DUE_AT
                    FROM QUIZ
                    WHERE QUIZ.CLASSROOM_ID = :classroom_id
                    ORDER BY QUIZ.DUE_AT
                ';
                $assignmentsStatement = oci_parse($databaseConnection, $assignmentsSQL);
                oci_bind_by_name($assignmentsStatement, ':classroom_id', $classroomId);
                if(oci_execute($assignmentsStatement, OCI_DEFAULT)) {
                    while ($assignment = oci_fetch_assoc($assignmentsStatement)) {
                        $assignments[] = [
                            'id' => $assignment['QUIZ_ID'],
                            'title' => $assignment['TITLE'],
                            'due' => $assignment['DUE_AT']
                        ];
                    }
                }
                oci_free_statement($assignmentsStatement);

                
                if($removeMember !== '') {
                    $removeSql = '
                        DELETE FROM "CLASSROOM_MEMBERSHIP" m
                        WHERE m."CLASSROOM_ID" = :classroom_id
                        AND m."USER_ID" = :member_id
                        AND m."ROLE" = \'student\'
                    ';
                    $removeStatement = oci_parse($databaseConnection, $removeSql);
                    oci_bind_by_name($removeStatement, ':classroom_id', $classroomId);
                    oci_bind_by_name($removeStatement, ':member_id', $removeMember);
                    if (!oci_execute($removeStatement)) {
                        $error = 'Error removing student.';
                    }
                    oci_free_statement($removeStatement);
                }

                if($error === '' && $addMember !== '') {
                    $addSql = '
                        INSERT INTO "CLASSROOM_MEMBERSHIP" ("CLASSROOM_ID", "USER_ID", "ROLE")
                        SELECT :classroom_id, APP_USER.USER_ID, \'student\'
                        FROM APP_USER
                        WHERE APP_USER.FIRST_NAME = :member_name;
                    ';
                    $addStatement = oci_parse($databaseConnection, $addSql);
                    oci_bind_by_name($addStatement, ':classroom_id', $classroomId);
                    oci_bind_by_name($addStatement, ':member_name', $addMember);
                    if (!oci_execute($addStatement)) {
                        $error = 'Error adding student.';
                    }
                    oci_free_statement($addStatement);
                }

                if($error === '') {
                    $membershipSql = '
                        SELECT u."USER_ID", u."EMAIL", u."FIRST_NAME"
                        FROM "CLASSROOM_MEMBERSHIP" m
                        JOIN "APP_USER" u
                        ON m."USER_ID" = u."USER_ID"
                        WHERE m."CLASSROOM_ID" = :classroom_id
                        AND u."IS_ACTIVE" = \'Y\'
                        AND m."ROLE" = \'student\'
                        ORDER BY u."FIRST_NAME"
                    ';
                    $membershipStatement = oci_parse($databaseConnection, $membershipSql);
                    oci_bind_by_name($membershipStatement, ':classroom_id', $classroomId);
                    if(oci_execute($membershipStatement, OCI_DEFAULT)) {
                        while ($member = oci_fetch_assoc($membershipStatement)) {
                            $members[] = [
                                'id' => $member['USER_ID'],
                                'email' => $member['EMAIL'],
                                'firstName' => $member['FIRST_NAME']
                            ];
                        }
                    }
                    oci_free_statement($membershipStatement);

                    // Assigned drills
                    $drillSql = '
                        SELECT d."DRILL_ID", d."TITLE"
                        FROM "DRILL" d
                        JOIN "CLASSROOM_DRILL" cd ON cd."DRILL_ID" = d."DRILL_ID"
                        WHERE cd."CLASSROOM_ID" = :classroom_id
                        ORDER BY d."TITLE"
                    ';
                    $drillStmt = oci_parse($databaseConnection, $drillSql);
                    oci_bind_by_name($drillStmt, ':classroom_id', $classroomId);
                    if (oci_execute($drillStmt)) {
                        while ($d = oci_fetch_assoc($drillStmt)) {
                            $drills[] = $d;
                        }
                    }
                    oci_free_statement($drillStmt);

                    // Classroom statistics
                    $numStudentsSql = '
                        SELECT COUNT(*) AS NUM_STUDENTS
                        FROM "CLASSROOM_MEMBERSHIP"
                        WHERE "CLASSROOM_ID" = :classroom_id
                        AND "ROLE" = \'student\'
                    ';
                    $numStudentsStmt = oci_parse($databaseConnection, $numStudentsSql);
                    oci_bind_by_name($numStudentsStmt, ':classroom_id', $classroomId);
                    if (oci_execute($numStudentsStmt)) {
                        $row = oci_fetch_assoc($numStudentsStmt);
                        if ($row) {
                            $stats['numStudents'] = intval($row['NUM_STUDENTS']);
                        }
                    }
                    oci_free_statement($numStudentsStmt);

                    $quizStatsSql = '
                        SELECT q."TITLE",
                            NVL(AVG(a."SCORE"), 0) AS AVG_SCORE,
                            COUNT(DISTINCT a."USER_ID") AS NUM_ATTEMPTED,
                            q."POINTS_POSSIBLE"
                        FROM "QUIZ" q
                        LEFT JOIN "QUIZ_ATTEMPT" a ON a."QUIZ_ID" = q."QUIZ_ID"
                        WHERE q."CLASSROOM_ID" = :classroom_id
                        GROUP BY q."QUIZ_ID", q."TITLE", q."POINTS_POSSIBLE"
                        ORDER BY q."TITLE"
                    ';
                    $quizStatsStmt = oci_parse($databaseConnection, $quizStatsSql);
                    oci_bind_by_name($quizStatsStmt, ':classroom_id', $classroomId);
                    if (oci_execute($quizStatsStmt)) {
                        $totalAvg = 0;
                        $countWithAvg = 0;
                        while ($row = oci_fetch_assoc($quizStatsStmt)) {
                            $avg = floatval($row['AVG_SCORE']);
                            $stats['quizStats'][] = [
                                'title' => $row['TITLE'],
                                'avgScore' => $avg,
                                'numAttempted' => intval($row['NUM_ATTEMPTED']),
                                'maxScore' => floatval($row['POINTS_POSSIBLE'])
                            ];
                            if ($avg > 0) {
                                $totalAvg += $avg;
                                $countWithAvg++;
                            }
                        }
                        if ($countWithAvg > 0) {
                            $stats['overallAvg'] = round($totalAvg / $countWithAvg, 1);
                        }
                    }
                    oci_free_statement($quizStatsStmt);

                    $attemptedSql = '
                        SELECT COUNT(DISTINCT a."USER_ID") AS NUM
                        FROM "QUIZ_ATTEMPT" a
                        JOIN "QUIZ" q ON q."QUIZ_ID" = a."QUIZ_ID"
                        WHERE q."CLASSROOM_ID" = :classroom_id
                    ';
                    $attemptedStmt = oci_parse($databaseConnection, $attemptedSql);
                    oci_bind_by_name($attemptedStmt, ':classroom_id', $classroomId);
                    if (oci_execute($attemptedStmt)) {
                        $row = oci_fetch_assoc($attemptedStmt);
                        if ($row) {
                            $stats['studentsWithAttempts'] = intval($row['NUM']);
                        }
                    }
                    oci_free_statement($attemptedStmt);

                }
            }
        }
        oci_free_statement($classroomStatement);

        oci_close($databaseConnection);
    }
?>



<!DOCTYPE html>
    <html lang="en" xmlns="http://www.w3.org/1999/xhtml">

    <!--
        Ben Kanter, Blake Culbertson, Andrew Gallimore, Enrique Lopez
        Last Modified: 11/26/26
        TEACHER.PHP
    -->

    <head>
        <title>HumGlot</title>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="stylesheet" href="css/global.css" />
        <link rel="stylesheet" href="css/teacher.css" />
        <link rel="stylesheet" href="css/components/list-area.css" />
        <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
        <script src="graph.js"></script>
    </head>
    <body>
        <?php require __DIR__ . '/header.php'; ?>

        <?php if ($error !== ''):
            ?>
                <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php
            require __DIR__ . '/footer.php';
            exit();
            endif; 
        ?>

        <div class="main">
            <div class="classroom-info">
                <h2>Classroom Information</h2>
                <!-- <p><a href="manage_textbooks.php">Manage Textbooks</a></p> -->
                <!-- <p><a href="manage_items.php">Free-floating Items</a></p> -->
                <!-- <p><a href="manage_drills.php">Manage Drills</a></p> -->
                <?php if(count($members) > 0) { ?>
                    <form method="post" action="teacher.php">
                        <legend>Manage Roster</legend>
                        <ul>
                        <?php foreach($members as $member) { ?>
                            <li>
                                <?= $member['firstName'] ?>
                                <br />
                                <button type="submit" class="button-secondary" name="removeMember" id="<?= $member['id'] ?>" value="<?= $member['id'] ?>">Remove</button>
                            </li>
                        <?php } ?>
                        </ul>
                    </form>
                    <form method="post" action="teacher.php">
                        <input type="text" name="addMember" value="" id="addStudent" placeholder="Student ID" />
                        <input type="submit" class="button-primary" value="Add Student" />
                    </form>
                <?php } else { ?>
                    <p>Roster empty.</p>
                <?php } ?>

                <br />
                <form method="post" action="signin.php">
                    <input class="button-secondary" type="submit" name="logout" value="Sign Out" />
                </form>
            </div>
    
            <div class="list-area">
                <h2>Classroom Statistics</h2>
                <p>Students: <?= htmlspecialchars($stats['numStudents'], ENT_QUOTES, 'UTF-8') ?>
                   | Overall average score: <?= htmlspecialchars($stats['overallAvg'], ENT_QUOTES, 'UTF-8') ?>
                   | Students with attempts: <?= htmlspecialchars($stats['studentsWithAttempts'], ENT_QUOTES, 'UTF-8') ?> / <?= htmlspecialchars($stats['numStudents'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php if (count($stats['quizStats']) > 0): ?>
                    <canvas id="quizScoresChart" width="600" height="300"></canvas>
                    <canvas id="completionChart" width="600" height="300"></canvas>
                    <form method="get" action="export_scores.php">
                        <input type="hidden" name="classroom" value="<?= $classroomId ?>" />
                        <input class="button-secondary" type="submit" value="Download scores (CSV)" />
                    </form>
                <?php else: ?>
                    <p>No quiz data yet.</p>
                <?php endif; ?>

                <h2>Quizzes</h2>
    
                <?php if (count($assignments) === 0): ?>
                    <p>No quizzes yet.</p>
                <?php else: ?>
                    <form class="quiz-list" action="edit_quiz.php" method="post">
                        <?php foreach ($assignments as $assignment): 
                            $dueLabel = 'No due date';
                            if (!empty($assignment['due']))
                            {
                                $dueLabel = 'Due on: ';
                                $date = DateTime::createFromFormat('d-M-y h.i.s.u A', $assignment['due']);
                                if ($date instanceof DateTime)
                                {
                                    $dueLabel .= $date->format('F j, Y, g:i A');
                                }
                                else
                                {
                                    $dueLabel .= $assignment['due'];
                                }
                            }
                        ?>
                        <div class="quiz-item<?= (!empty($assignment['due']) && strtotime($assignment['due']) < time()) ? ' past-due' : '' ?>">
                            <div class="row">
                                <button type="submit" class="button-secondary" formaction="viewquiz_t.php" name="quizId" value="<?= $assignment['id'] ?>">
                                    <?= htmlspecialchars($assignment['title'], ENT_QUOTES, 'UTF-8') ?>
                                </button>
                                <button type="submit" class="edit" name="quizId" id="<?= $assignment['id'] ?>" value="<?= $assignment['id'] ?>">
                                    <svg width="32px" height="32px" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M17.0671 2.27157C17.5 2.09228 17.9639 2 18.4324 2C18.9009 2 19.3648 2.09228 19.7977 2.27157C20.2305 2.45086 20.6238 2.71365 20.9551 3.04493C21.2864 3.37621 21.5492 3.7695 21.7285 4.20235C21.9077 4.63519 22 5.09911 22 5.56761C22 6.03611 21.9077 6.50003 21.7285 6.93288C21.5492 7.36572 21.2864 7.75901 20.9551 8.09029L20.4369 8.60845L15.3916 3.56308L15.9097 3.04493C16.241 2.71365 16.6343 2.45086 17.0671 2.27157Z" fill="#000000"/>
                                        <path d="M13.9774 4.9773L3.6546 15.3001C3.53154 15.4231 3.44273 15.5762 3.39694 15.7441L2.03526 20.7369C1.94084 21.0831 2.03917 21.4534 2.29292 21.7071C2.54667 21.9609 2.91693 22.0592 3.26314 21.9648L8.25597 20.6031C8.42387 20.5573 8.57691 20.4685 8.69996 20.3454L19.0227 10.0227L13.9774 4.9773Z" fill="#000000"/>
                                    </svg>
                                </button>
                            </div>
    
                            <p for="<?= $assignment['id'] ?>"><?= htmlspecialchars($dueLabel, ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                        <?php endforeach; ?>
                    </form>
                    <br />
                <?php endif; ?>
    
                <div class="quiz-actions">
                    <form method="get" action="create_quiz.php">
                        <input type="hidden" name="id" value="<?= $classroomId ?>" />
                        <input class="button-primary" type="submit" value="Make quiz" />
                    </form>
                    <form method="get" action="delete_quiz.php">
                        <input type="hidden" name="id" value="<?= $classroomId ?>" />
                        <input class="button-primary" type="submit" value="Delete quiz" />
                    </form>
                </div>
    
                <?php require __DIR__ . '/footer.php'; ?>
            
            </div>  <!-- End of list-area -->

        </div> <!-- End of main container -->
    </body>
    <script src="nav_classroom.js"></script>
    <script>
        const classroomStats = <?= json_encode($stats, JSON_UNESCAPED_UNICODE) ?>;
        if (typeof renderClassroomStats === 'function') {
            renderClassroomStats(classroomStats);
        }
    </script>
</html>
