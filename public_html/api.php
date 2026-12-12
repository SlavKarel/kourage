<?php
declare(strict_types=1);
require_once __DIR__.'/push.php';
$requestStarted=microtime(true);
// PHP 8.1+; PDO SQLite. Keep ../private OUTSIDE the public directory.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$rememberCookie = 'kourage_remember';
$rememberLifetime = 180 * 24 * 60 * 60;
session_name('kourage_session');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
ini_set('session.use_strict_mode', '1');

const DB_SCHEMA_VERSION = 3;

function kourageLog(string $message): void {
    global $private;
    if(!isset($private)||!is_dir($private)||!is_writable($private))return;
    $path=$private.'/kourage-runtime.log';
    $size=is_file($path)?filesize($path):0;
    if($size!==false&&$size>=2*1024*1024)return;
    @file_put_contents($path,gmdate('c').' '.$message."\n",FILE_APPEND|LOCK_EX);
    if(is_file($path))@chmod($path,0600);
}

function reply(array $data, int $status = 200): never {
    global $requestStarted,$action;
    $elapsedMs=(microtime(true)-$requestStarted)*1000;
    header('Server-Timing: app;dur='.number_format($elapsedMs,1,'.',''));
    if($elapsedMs>=2000)kourageLog('slow action='.($action??'bootstrap').' duration_ms='.(int)$elapsedMs.' status='.$status);
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $message, int $status = 400): never { reply(['error'=>$message], $status); }
function textValue(array $data, string $key, int $max, bool $required = false): string {
    $value = $data[$key] ?? '';
    if (!is_string($value)) fail('Некорректное поле: '.$key);
    $value = trim($value);
    if (($required && $value === '') || strlen($value) > $max) fail('Проверьте заполнение поля: '.$key);
    return $value;
}
function passwordValue(array $data, string $key = 'password'): string {
    $value = $data[$key] ?? null;
    if (!is_string($value) || strlen($value) < 6 || strlen($value) > 72) fail('Пароль должен содержать от 6 до 72 байт. Для латиницы это от 6 до 72 символов.');
    return $value;
}
function run(PDO $db, string $sql, array $params = []): PDOStatement {
    $stmt = $db->prepare($sql); $stmt->execute($params); return $stmt;
}
function publicUser(array $user): array {
    return array_intersect_key($user, array_flip(['id','name','login','role','active','created_at']));
}
function requireAdmin(array $user): void { if ($user['role'] !== 'admin') fail('Доступ только для преподавателя.',403); }
function ownerUserId(PDO $db): int {
    $stored=(int)(run($db,"SELECT value FROM app_meta WHERE key='owner_user_id'")->fetchColumn()?:0);
    if($stored>0&&(bool)run($db,"SELECT 1 FROM users WHERE id=? AND role='admin' AND deleted_at IS NULL",[$stored])->fetchColumn())return $stored;
    $owner=(int)$db->query("SELECT MIN(id) FROM users WHERE role='admin' AND deleted_at IS NULL")->fetchColumn();
    if($owner>0)run($db,"INSERT INTO app_meta(key,value) VALUES('owner_user_id',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value",[(string)$owner]);
    return $owner;
}
function teacherAccessStatus(PDO $db, array $user): string {
    if(($user['role']??'')!=='admin')return '';
    if((int)$user['id']===ownerUserId($db))return 'owner';
    $account=run($db,'SELECT access_type,subscription_until FROM teacher_accounts WHERE teacher_id=?',[$user['id']])->fetch();
    if(!$account||$account['access_type']!=='subscription')return 'early_access';
    return $account['subscription_until']===null||$account['subscription_until']===''||$account['subscription_until']>=gmdate('Y-m-d')?'subscription':'early_access';
}
function requireOwner(PDO $db, array $user): void {
    requireAdmin($user);
    $ownerId = ownerUserId($db);
    if ((int)$user['id'] !== $ownerId) fail('Добавлять преподавателей может только владелец кабинета.',403);
}
function requireOwnedStudent(PDO $db, array $user, int $studentId, bool $activeOnly = false): array {
    requireAdmin($user);
    $sql = "SELECT u.* FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.id=? AND u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL".($activeOnly?' AND u.active=1':'');
    $student = run($db,$sql,[$studentId,$user['id']])->fetch();
    if (!$student) fail($activeOnly?'Активный ученик не найден.':'Ученик не найден.',404);
    return $student;
}
function requirePrimaryStudent(PDO $db, array $user, int $studentId): array {
    $student=requireOwnedStudent($db,$user,$studentId);
    if((int)$student['teacher_id']!==(int)$user['id'])fail('Управлять общим аккаунтом ученика может его основной преподаватель.',403);
    return $student;
}
function studentContexts(PDO $db, array $user): array {
    if ($user['role'] !== 'student') return [];
    return run($db,"SELECT st.teacher_id,st.subject,u.name AS teacher_name FROM student_teachers st JOIN users u ON u.id=st.teacher_id WHERE st.student_id=? AND u.role='admin' AND u.active=1 AND u.deleted_at IS NULL ORDER BY st.created_at,st.teacher_id",[$user['id']])->fetchAll();
}
function activeTeacherId(PDO $db, array $user): int {
    if ($user['role'] === 'admin') return (int)$user['id'];
    $contexts=studentContexts($db,$user);
    if (!$contexts) return (int)($user['teacher_id'] ?? 0);
    $selected=(int)($_SESSION['teacher_context_id'] ?? 0);
    foreach($contexts as $context) if((int)$context['teacher_id']===$selected) return $selected;
    $selected=(int)$contexts[0]['teacher_id'];
    $_SESSION['teacher_context_id']=$selected;
    return $selected;
}
function activeStudentSubject(PDO $db, array $user): string {
    if ($user['role'] !== 'student') return 'Информатика';
    $subject = run($db,'SELECT subject FROM student_teachers WHERE student_id=? AND teacher_id=?',[$user['id'],activeTeacherId($db,$user)])->fetchColumn();
    return in_array($subject,['Информатика','Математика'],true) ? $subject : 'Информатика';
}
function bankSubject(array $data): string {
    $subject=textValue($data,'subject',100,true);
    if(!in_array($subject,['Информатика','Математика'],true))fail('Выберите банк: Информатика или Математика.');
    return $subject;
}
function validLink(string $url): string {
    if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)), ['http','https'],true))) fail('Укажите ссылку, начинающуюся с https:// или http://.');
    return $url;
}
function validDate(string $date): string {
    if ($date === '') return '';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) fail('Некорректная дата.');
    return $date;
}
function idValue(array $data, string $key): int {
    $id = filter_var($data[$key] ?? null,FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) fail('Некорректный идентификатор.');
    return $id;
}
function normalizedAnswer(string $value): string {
    $value = trim((string)preg_replace('/\s+/u',' ',$value));
    return function_exists('mb_strtolower') ? mb_strtolower($value,'UTF-8') : strtolower($value);
}
function editorAssignment(PDO $db, int $studentId, int $teacherId): ?array {
    $assignment = run($db,'SELECT student_id,bank_item_id,title,prompt,correct_answer,explanation,updated_at FROM editor_assignments_context WHERE student_id=? AND teacher_id=?',[$studentId,$teacherId])->fetch();
    if (!$assignment) return null;
    $assignment['student_id'] = (int)$assignment['student_id'];
    $assignment['bank_item_id'] = $assignment['bank_item_id'] === null ? null : (int)$assignment['bank_item_id'];
    $assignment['files'] = $assignment['bank_item_id'] ? run($db,'SELECT id,bank_item_id,name,size,mime FROM question_bank_files WHERE bank_item_id=? AND deleted=0 ORDER BY id',[$assignment['bank_item_id']])->fetchAll() : [];
    return $assignment;
}
function clearRemember(PDO $db, string $cookieName, bool $secure): void {
    $value = $_COOKIE[$cookieName] ?? '';
    if (is_string($value) && preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/D',$value,$parts)) {
        run($db,'DELETE FROM remember_tokens WHERE selector=?',[$parts[1]]);
    }
    setcookie($cookieName,'',['expires'=>time()-3600,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
    unset($_COOKIE[$cookieName]);
}
function issueRemember(PDO $db, array $user, string $cookieName, int $lifetime, bool $secure): void {
    $selector = bin2hex(random_bytes(16));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + $lifetime;
    run($db,'INSERT INTO remember_tokens(selector,user_id,token_hash,auth_version,expires_at) VALUES(?,?,?,?,?)',[
        $selector,$user['id'],hash('sha256',$validator),(int)$user['auth_version'],$expires
    ]);
    setcookie($cookieName,$selector.'.'.$validator,['expires'=>$expires,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
}
function restoreRemember(PDO $db, string $cookieName, bool $secure): array|false {
    $value = $_COOKIE[$cookieName] ?? '';
    if (!is_string($value) || !preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/D',$value,$parts)) {
        if ($value !== '') clearRemember($db,$cookieName,$secure);
        return false;
    }
    $row = run($db,'SELECT r.token_hash,r.auth_version AS remembered_version,r.expires_at,u.* FROM remember_tokens r JOIN users u ON u.id=r.user_id WHERE r.selector=?',[$parts[1]])->fetch();
    if (!$row || (int)$row['expires_at'] < time() || !(int)$row['active'] || $row['deleted_at'] !== null || (int)$row['remembered_version'] !== (int)$row['auth_version'] || !hash_equals($row['token_hash'],hash('sha256',$parts[2]))) {
        clearRemember($db,$cookieName,$secure);
        return false;
    }
    run($db,'UPDATE remember_tokens SET last_used_at=? WHERE selector=?',[time(),$parts[1]]);
    session_regenerate_id(true);
    $_SESSION['uid'] = $row['id'];
    $_SESSION['auth_version'] = (int)$row['auth_version'];
    $_SESSION['last_seen'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return $row;
}

try {
    $private = dirname(__DIR__).'/private';
    if (!is_dir($private) || !is_writable($private)) fail('Не найдена доступная для записи папка private. Проверьте установку по инструкции.',503);
    $db = new PDO('sqlite:'.$private.'/kourage.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000; PRAGMA synchronous=NORMAL;');
    $hasSchemaTable=(bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='app_meta'")->fetchColumn();
    $schemaVersion=$hasSchemaTable?(int)(run($db,"SELECT value FROM app_meta WHERE key='schema_version'")->fetchColumn()?:0):0;
    if($schemaVersion<DB_SCHEMA_VERSION){
        $db->exec('BEGIN EXCLUSIVE');
        try{
            $db->exec('CREATE TABLE IF NOT EXISTS app_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
            $schemaVersion=(int)(run($db,"SELECT value FROM app_meta WHERE key='schema_version'")->fetchColumn()?:0);
            if($schemaVersion<DB_SCHEMA_VERSION){
    $db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, login TEXT NOT NULL UNIQUE COLLATE NOCASE, password_hash TEXT NOT NULL, role TEXT NOT NULL CHECK(role IN ('admin','student')), teacher_id INTEGER, active INTEGER NOT NULL DEFAULT 1, auth_version INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));
    CREATE TABLE IF NOT EXISTS student_teachers (student_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, teacher_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, subject TEXT NOT NULL DEFAULT 'Информатика', created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), PRIMARY KEY(student_id,teacher_id));
    CREATE INDEX IF NOT EXISTS idx_student_teachers_teacher ON student_teachers(teacher_id,student_id);
    CREATE TABLE IF NOT EXISTS tasks (id INTEGER PRIMARY KEY, student_id INTEGER NOT NULL REFERENCES users(id), teacher_id INTEGER REFERENCES users(id), title TEXT NOT NULL, subject TEXT NOT NULL, description TEXT NOT NULL, resource_url TEXT NOT NULL DEFAULT '', due_date TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'assigned' CHECK(status IN ('assigned','submitted','revision','done')), solution TEXT NOT NULL DEFAULT '', solution_url TEXT NOT NULL DEFAULT '', feedback TEXT NOT NULL DEFAULT '', score INTEGER, max_score INTEGER NOT NULL DEFAULT 10, submitted_at TEXT, completed_at TEXT, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));
    CREATE INDEX IF NOT EXISTS idx_tasks_student_updated ON tasks(student_id, updated_at DESC);
    CREATE TABLE IF NOT EXISTS attachments (id INTEGER PRIMARY KEY, task_id INTEGER NOT NULL REFERENCES tasks(id), uploader_id INTEGER NOT NULL REFERENCES users(id), kind TEXT NOT NULL CHECK(kind IN ('material','solution')), name TEXT NOT NULL, storage_name TEXT NOT NULL UNIQUE, size INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));
    CREATE INDEX IF NOT EXISTS idx_attachments_task ON attachments(task_id,deleted);
    CREATE TABLE IF NOT EXISTS classwork_files (id INTEGER PRIMARY KEY, student_id INTEGER NOT NULL REFERENCES users(id), uploader_id INTEGER NOT NULL REFERENCES users(id), name TEXT NOT NULL, relative_path TEXT NOT NULL, storage_name TEXT NOT NULL UNIQUE, size INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));
    CREATE INDEX IF NOT EXISTS idx_classwork_student ON classwork_files(student_id,deleted,relative_path);
    CREATE TABLE IF NOT EXISTS editor_presence_context (student_id INTEGER NOT NULL REFERENCES users(id), teacher_id INTEGER NOT NULL REFERENCES users(id), user_id INTEGER NOT NULL REFERENCES users(id), file_id INTEGER, cursor_start INTEGER NOT NULL DEFAULT 0, cursor_end INTEGER NOT NULL DEFAULT 0, last_seen INTEGER NOT NULL, PRIMARY KEY(student_id,teacher_id,user_id));
    CREATE INDEX IF NOT EXISTS idx_editor_presence_context_seen ON editor_presence_context(student_id,teacher_id,last_seen);
    CREATE TABLE IF NOT EXISTS editor_runs_context (student_id INTEGER NOT NULL REFERENCES users(id), teacher_id INTEGER NOT NULL REFERENCES users(id), file_id INTEGER NOT NULL REFERENCES classwork_files(id), run_id TEXT NOT NULL, runner_id INTEGER NOT NULL REFERENCES users(id), status TEXT NOT NULL CHECK(status IN ('running','done','error','stopped')), stdin TEXT NOT NULL DEFAULT '', output TEXT NOT NULL DEFAULT '', updated_at INTEGER NOT NULL, PRIMARY KEY(student_id,teacher_id));
    CREATE TABLE IF NOT EXISTS remember_tokens (selector TEXT PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, token_hash TEXT NOT NULL, auth_version INTEGER NOT NULL, expires_at INTEGER NOT NULL, last_used_at INTEGER NOT NULL DEFAULT (strftime('%s','now')));
    CREATE INDEX IF NOT EXISTS idx_remember_user ON remember_tokens(user_id);
    CREATE TABLE IF NOT EXISTS question_bank (id INTEGER PRIMARY KEY, teacher_id INTEGER NOT NULL REFERENCES users(id), title TEXT NOT NULL, subject TEXT NOT NULL, topic TEXT NOT NULL DEFAULT '', exam_number INTEGER CHECK(exam_number BETWEEN 1 AND 27), difficulty TEXT NOT NULL DEFAULT 'medium' CHECK(difficulty IN ('easy','medium','hard')), prompt TEXT NOT NULL, correct_answer TEXT NOT NULL, explanation TEXT NOT NULL DEFAULT '', default_score INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), deleted_at TEXT);
    CREATE INDEX IF NOT EXISTS idx_question_bank_teacher ON question_bank(teacher_id,deleted_at,updated_at DESC);
    CREATE TABLE IF NOT EXISTS question_bank_parts (id INTEGER PRIMARY KEY, bank_item_id INTEGER NOT NULL REFERENCES question_bank(id) ON DELETE CASCADE, part_number INTEGER NOT NULL CHECK(part_number IN (19,20,21)), prompt TEXT NOT NULL, correct_answer TEXT NOT NULL, explanation TEXT NOT NULL DEFAULT '', default_score INTEGER NOT NULL DEFAULT 1, UNIQUE(bank_item_id,part_number));
    CREATE INDEX IF NOT EXISTS idx_question_bank_parts_item ON question_bank_parts(bank_item_id,part_number);
    CREATE TABLE IF NOT EXISTS question_bank_files (id INTEGER PRIMARY KEY, bank_item_id INTEGER NOT NULL REFERENCES question_bank(id), uploader_id INTEGER NOT NULL REFERENCES users(id), name TEXT NOT NULL, storage_name TEXT NOT NULL UNIQUE, size INTEGER NOT NULL, mime TEXT NOT NULL DEFAULT 'application/octet-stream', deleted INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));
    CREATE INDEX IF NOT EXISTS idx_question_bank_files_item ON question_bank_files(bank_item_id,deleted,id);
    CREATE TABLE IF NOT EXISTS editor_assignments_context (student_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, teacher_id INTEGER NOT NULL REFERENCES users(id), bank_item_id INTEGER REFERENCES question_bank(id), title TEXT NOT NULL, prompt TEXT NOT NULL, correct_answer TEXT NOT NULL DEFAULT '', explanation TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), PRIMARY KEY(student_id,teacher_id));
    CREATE TABLE IF NOT EXISTS homeworks (id INTEGER PRIMARY KEY, student_id INTEGER NOT NULL REFERENCES users(id), created_by INTEGER NOT NULL REFERENCES users(id), group_id TEXT, title TEXT NOT NULL, subject TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', due_date TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'assigned' CHECK(status IN ('assigned','submitted','revision','done')), feedback TEXT NOT NULL DEFAULT '', score INTEGER, max_score INTEGER NOT NULL DEFAULT 1, submitted_at TEXT, completed_at TEXT, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), deleted_at TEXT);
    CREATE INDEX IF NOT EXISTS idx_homeworks_student ON homeworks(student_id,deleted_at,updated_at DESC);
    CREATE INDEX IF NOT EXISTS idx_homeworks_group ON homeworks(group_id);
    CREATE TABLE IF NOT EXISTS homework_questions (id INTEGER PRIMARY KEY, homework_id INTEGER NOT NULL REFERENCES homeworks(id), bank_item_id INTEGER REFERENCES question_bank(id), part_number INTEGER, position INTEGER NOT NULL, title TEXT NOT NULL, prompt TEXT NOT NULL, correct_answer TEXT NOT NULL, explanation TEXT NOT NULL DEFAULT '', max_score INTEGER NOT NULL DEFAULT 1, answer_text TEXT NOT NULL DEFAULT '', code_text TEXT NOT NULL DEFAULT '', teacher_feedback TEXT NOT NULL DEFAULT '', awarded_score INTEGER, auto_correct INTEGER, UNIQUE(homework_id,position));
    CREATE INDEX IF NOT EXISTS idx_homework_questions_homework ON homework_questions(homework_id,position);
    CREATE TABLE IF NOT EXISTS homework_files (id INTEGER PRIMARY KEY, question_id INTEGER NOT NULL REFERENCES homework_questions(id), uploader_id INTEGER NOT NULL REFERENCES users(id), name TEXT NOT NULL, storage_name TEXT NOT NULL UNIQUE, size INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));
    CREATE INDEX IF NOT EXISTS idx_homework_files_question ON homework_files(question_id,deleted);
    CREATE TABLE IF NOT EXISTS meetings (id INTEGER PRIMARY KEY, teacher_id INTEGER NOT NULL REFERENCES users(id), student_id INTEGER NOT NULL REFERENCES users(id), room_name TEXT NOT NULL UNIQUE, room_url TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','ended')), expires_at INTEGER NOT NULL, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), ended_at TEXT);
    CREATE INDEX IF NOT EXISTS idx_meetings_student_status ON meetings(student_id,status,expires_at DESC);
    CREATE TABLE IF NOT EXISTS whiteboards (id INTEGER PRIMARY KEY, teacher_id INTEGER NOT NULL REFERENCES users(id), student_id INTEGER NOT NULL REFERENCES users(id), title TEXT NOT NULL, board_key TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), deleted_at TEXT);
    CREATE INDEX IF NOT EXISTS idx_whiteboards_teacher_student ON whiteboards(teacher_id,student_id,deleted_at,updated_at DESC);
    CREATE INDEX IF NOT EXISTS idx_whiteboards_student ON whiteboards(student_id,deleted_at,updated_at DESC);
    CREATE TABLE IF NOT EXISTS whiteboard_records (board_id INTEGER NOT NULL REFERENCES whiteboards(id) ON DELETE CASCADE, record_id TEXT NOT NULL, record_json TEXT NOT NULL, updated_revision INTEGER NOT NULL, PRIMARY KEY(board_id,record_id));
    CREATE TABLE IF NOT EXISTS whiteboard_changes (board_id INTEGER NOT NULL REFERENCES whiteboards(id) ON DELETE CASCADE, revision INTEGER NOT NULL, changed_json TEXT NOT NULL, removed_json TEXT NOT NULL, actor_id INTEGER NOT NULL REFERENCES users(id), created_at INTEGER NOT NULL, PRIMARY KEY(board_id,revision));
    CREATE INDEX IF NOT EXISTS idx_whiteboard_changes_board_revision ON whiteboard_changes(board_id,revision);
    CREATE TABLE IF NOT EXISTS whiteboard_presence (board_id INTEGER NOT NULL REFERENCES whiteboards(id) ON DELETE CASCADE, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, presence_json TEXT NOT NULL, last_seen INTEGER NOT NULL, PRIMARY KEY(board_id,user_id));
    CREATE INDEX IF NOT EXISTS idx_whiteboard_presence_seen ON whiteboard_presence(board_id,last_seen);
    CREATE TABLE IF NOT EXISTS push_subscriptions (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, endpoint TEXT NOT NULL UNIQUE, p256dh TEXT NOT NULL, auth TEXT NOT NULL, user_agent TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));
    CREATE INDEX IF NOT EXISTS idx_push_subscriptions_user ON push_subscriptions(user_id,updated_at DESC);
    CREATE TABLE IF NOT EXISTS attempts (key TEXT PRIMARY KEY, count INTEGER NOT NULL, until INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS teacher_accounts (teacher_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE, access_type TEXT NOT NULL DEFAULT 'early_access' CHECK(access_type IN ('owner','early_access','subscription')), subscription_until TEXT, note TEXT NOT NULL DEFAULT '', last_seen_at TEXT, updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')));");
    $userColumns = array_column($db->query('PRAGMA table_info(users)')->fetchAll(),'name');
    if (!in_array('deleted_at',$userColumns,true)) $db->exec('ALTER TABLE users ADD COLUMN deleted_at TEXT');
    if (!in_array('teacher_id',$userColumns,true)) $db->exec('ALTER TABLE users ADD COLUMN teacher_id INTEGER');
    $ownerId=(int)$db->query("SELECT MIN(id) FROM users WHERE role='admin' AND deleted_at IS NULL")->fetchColumn();
    if($ownerId>0){
        run($db,"INSERT INTO app_meta(key,value) VALUES('owner_user_id',?) ON CONFLICT(key) DO NOTHING",[(string)$ownerId]);
        $ownerId=(int)(run($db,"SELECT value FROM app_meta WHERE key='owner_user_id'")->fetchColumn()?:$ownerId);
        run($db,"INSERT INTO teacher_accounts(teacher_id,access_type) SELECT id,CASE WHEN id=? THEN 'owner' ELSE 'early_access' END FROM users WHERE role='admin' AND deleted_at IS NULL ON CONFLICT(teacher_id) DO UPDATE SET access_type=CASE WHEN teacher_accounts.teacher_id=? THEN 'owner' ELSE teacher_accounts.access_type END",[$ownerId,$ownerId]);
    }
    $db->exec("UPDATE users SET teacher_id=(SELECT MIN(id) FROM users WHERE role='admin' AND deleted_at IS NULL) WHERE role='student' AND teacher_id IS NULL");
    $db->exec("INSERT OR IGNORE INTO student_teachers(student_id,teacher_id,subject) SELECT id,teacher_id,'Информатика' FROM users WHERE role='student' AND teacher_id IS NOT NULL AND deleted_at IS NULL");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_users_teacher ON users(teacher_id,role,deleted_at,active,name)');
    $taskColumns = array_column($db->query('PRAGMA table_info(tasks)')->fetchAll(),'name');
    if (!in_array('deleted_at',$taskColumns,true)) $db->exec('ALTER TABLE tasks ADD COLUMN deleted_at TEXT');
    if (!in_array('group_id',$taskColumns,true)) $db->exec('ALTER TABLE tasks ADD COLUMN group_id TEXT');
    if (!in_array('teacher_id',$taskColumns,true)) $db->exec('ALTER TABLE tasks ADD COLUMN teacher_id INTEGER REFERENCES users(id)');
    $db->exec('UPDATE tasks SET teacher_id=(SELECT teacher_id FROM users WHERE users.id=tasks.student_id) WHERE teacher_id IS NULL');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_tasks_teacher ON tasks(teacher_id,deleted_at,updated_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_tasks_group ON tasks(group_id)');
    $attachmentColumns=array_column($db->query('PRAGMA table_info(attachments)')->fetchAll(),'name');
    if(!in_array('relative_path',$attachmentColumns,true))$db->exec('ALTER TABLE attachments ADD COLUMN relative_path TEXT');
    $db->exec("UPDATE attachments SET relative_path=name WHERE relative_path IS NULL OR relative_path=''");
    $bankColumns=array_column($db->query('PRAGMA table_info(question_bank)')->fetchAll(),'name');
    if(!in_array('exam_number',$bankColumns,true))$db->exec('ALTER TABLE question_bank ADD COLUMN exam_number INTEGER');
    $db->exec('CREATE TABLE IF NOT EXISTS question_bank_parts (id INTEGER PRIMARY KEY, bank_item_id INTEGER NOT NULL REFERENCES question_bank(id) ON DELETE CASCADE, part_number INTEGER NOT NULL CHECK(part_number IN (19,20,21)), prompt TEXT NOT NULL, correct_answer TEXT NOT NULL, explanation TEXT NOT NULL DEFAULT \'\', default_score INTEGER NOT NULL DEFAULT 1, UNIQUE(bank_item_id,part_number))');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_question_bank_parts_item ON question_bank_parts(bank_item_id,part_number)');
    $homeworkQuestionColumns=array_column($db->query('PRAGMA table_info(homework_questions)')->fetchAll(),'name');
    if(!in_array('part_number',$homeworkQuestionColumns,true))$db->exec('ALTER TABLE homework_questions ADD COLUMN part_number INTEGER');
    $db->exec("UPDATE question_bank SET subject='Информатика' WHERE subject NOT IN ('Информатика','Математика')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_question_bank_subject ON question_bank(subject,deleted_at,updated_at DESC)');
    $classworkColumns=array_column($db->query('PRAGMA table_info(classwork_files)')->fetchAll(),'name');
    if(!in_array('teacher_id',$classworkColumns,true))$db->exec('ALTER TABLE classwork_files ADD COLUMN teacher_id INTEGER REFERENCES users(id)');
    if(!in_array('revision',$classworkColumns,true))$db->exec('ALTER TABLE classwork_files ADD COLUMN revision INTEGER NOT NULL DEFAULT 1');
    if(!in_array('updated_at',$classworkColumns,true))$db->exec("ALTER TABLE classwork_files ADD COLUMN updated_at TEXT");
    $db->exec("UPDATE classwork_files SET updated_at=created_at WHERE updated_at IS NULL OR updated_at=''");
    $db->exec('UPDATE classwork_files SET teacher_id=(SELECT teacher_id FROM users WHERE users.id=classwork_files.student_id) WHERE teacher_id IS NULL');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_classwork_teacher_student ON classwork_files(teacher_id,student_id,deleted,relative_path)');
    $meetingColumns=array_column($db->query('PRAGMA table_info(meetings)')->fetchAll(),'name');
    if(!in_array('host_ready_at',$meetingColumns,true))$db->exec('ALTER TABLE meetings ADD COLUMN host_ready_at INTEGER');
    $legacyTables=array_column($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('editor_assignments','editor_presence','editor_runs')")->fetchAll(),'name');
    if(in_array('editor_assignments',$legacyTables,true)&&(int)$db->query('SELECT COUNT(*) FROM editor_assignments_context')->fetchColumn()===0)$db->exec('INSERT OR IGNORE INTO editor_assignments_context(student_id,teacher_id,bank_item_id,title,prompt,correct_answer,explanation,updated_at) SELECT student_id,teacher_id,bank_item_id,title,prompt,correct_answer,explanation,updated_at FROM editor_assignments');
    if(in_array('editor_presence',$legacyTables,true)&&(int)$db->query('SELECT COUNT(*) FROM editor_presence_context')->fetchColumn()===0)$db->exec('INSERT OR IGNORE INTO editor_presence_context(student_id,teacher_id,user_id,file_id,cursor_start,cursor_end,last_seen) SELECT p.student_id,COALESCE(f.teacher_id,u.teacher_id),p.user_id,p.file_id,p.cursor_start,p.cursor_end,p.last_seen FROM editor_presence p JOIN users u ON u.id=p.student_id LEFT JOIN classwork_files f ON f.id=p.file_id WHERE COALESCE(f.teacher_id,u.teacher_id) IS NOT NULL');
    if(in_array('editor_runs',$legacyTables,true)&&(int)$db->query('SELECT COUNT(*) FROM editor_runs_context')->fetchColumn()===0)$db->exec('INSERT OR IGNORE INTO editor_runs_context(student_id,teacher_id,file_id,run_id,runner_id,status,stdin,output,updated_at) SELECT r.student_id,COALESCE(f.teacher_id,u.teacher_id),r.file_id,r.run_id,r.runner_id,r.status,r.stdin,r.output,r.updated_at FROM editor_runs r JOIN users u ON u.id=r.student_id LEFT JOIN classwork_files f ON f.id=r.file_id WHERE COALESCE(f.teacher_id,u.teacher_id) IS NOT NULL');
    $whiteboardColumns=array_column($db->query('PRAGMA table_info(whiteboards)')->fetchAll(),'name');
    if(!in_array('provider',$whiteboardColumns,true))$db->exec("ALTER TABLE whiteboards ADD COLUMN provider TEXT NOT NULL DEFAULT 'wbo'");
    if(!in_array('sync_revision',$whiteboardColumns,true))$db->exec('ALTER TABLE whiteboards ADD COLUMN sync_revision INTEGER NOT NULL DEFAULT 0');
    $db->exec("DELETE FROM whiteboards WHERE provider IN ('wbo','tldraw')");
    $db->exec('DELETE FROM editor_presence_context WHERE last_seen < '.(time()-60));
    $db->exec('DELETE FROM whiteboard_presence WHERE last_seen < '.(time()-60));
    $db->exec('DELETE FROM whiteboard_changes WHERE revision < COALESCE((SELECT MAX(1,whiteboards.sync_revision-500) FROM whiteboards WHERE whiteboards.id=whiteboard_changes.board_id),1)');
                run($db,"INSERT INTO app_meta(key,value) VALUES('schema_version',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value",[(string)DB_SCHEMA_VERSION]);
            }
            $db->exec('COMMIT');
        }catch(Throwable $migrationError){
            if($db->inTransaction())$db->exec('ROLLBACK');
            throw $migrationError;
        }
    }
    $walConfigured=(string)(run($db,"SELECT value FROM app_meta WHERE key='journal_mode'")->fetchColumn()?:'')==='wal';
    if(!$walConfigured){
        $journalMode=strtolower((string)$db->query('PRAGMA journal_mode=WAL')->fetchColumn());
        if($journalMode==='wal')run($db,"INSERT INTO app_meta(key,value) VALUES('journal_mode','wal') ON CONFLICT(key) DO UPDATE SET value=excluded.value");
        else kourageLog('wal_unavailable mode='.$journalMode);
    }
    if (is_file($private.'/kourage.sqlite')) @chmod($private.'/kourage.sqlite',0600);
    $action = $_GET['action'] ?? 'bootstrap';
    $method = $_SERVER['REQUEST_METHOD'];
    $data = [];
    if ($method === 'POST') {
        $largeUploadActions=['upload','classwork_upload','homework_file_upload','bank_file_upload','whiteboard_sync'];
        $largeEditorActions=['editor_sync','editor_save','editor_run_update'];
        $requestLimit=in_array($action,$largeUploadActions,true)?11*1024*1024:(in_array($action,$largeEditorActions,true)?11*1024*1024:200000);
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $requestLimit) fail('Слишком большой запрос.',413);
        if (in_array($action,['upload','classwork_upload','homework_file_upload','bank_file_upload'],true)) { $data = $_POST; } else {
        $jsonLimit=$action==='whiteboard_sync'?11*1024*1024:(in_array($action,$largeEditorActions,true)?11*1024*1024:200000);
        $raw = file_get_contents('php://input',false,null,0,$jsonLimit+1);
        if (strlen($raw) > $jsonLimit) fail('Слишком большой запрос.',413);
        $data = json_decode($raw,true);
        if (!is_array($data)) fail('Некорректный запрос.');
        }
    } elseif ($method !== 'GET') fail('Метод не поддерживается.',405);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    if($method==='POST'&&!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??''))fail('Обновите страницу и повторите действие.',403);
    $installed = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn() > 0;
    $user = isset($_SESSION['uid']) ? run($db,'SELECT * FROM users WHERE id=?',[$_SESSION['uid']])->fetch() : false;
    if ($user && (!(int)$user['active'] || (int)$user['auth_version'] !== (int)($_SESSION['auth_version'] ?? -1) || time() - (int)($_SESSION['last_seen'] ?? 0) > 43200)) {
        unset($_SESSION['uid'],$_SESSION['auth_version']); $user = false;
    }
    if (!$user) $user = restoreRemember($db,$rememberCookie,$secure);
    if ($user && time()-(int)($_SESSION['last_seen']??0)>=300) $_SESSION['last_seen'] = time();
    if ($user && $user['role']==='student') activeTeacherId($db,$user);
    if($user&&$user['role']==='admin'){
        $access=(int)$user['id']===ownerUserId($db)?'owner':'early_access';
        run($db,'INSERT OR IGNORE INTO teacher_accounts(teacher_id,access_type) VALUES(?,?)',[$user['id'],$access]);
        run($db,"UPDATE teacher_accounts SET last_seen_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE teacher_id=? AND (last_seen_at IS NULL OR last_seen_at < strftime('%Y-%m-%dT%H:%M:%SZ','now','-5 minutes'))",[$user['id']]);
    }
    $sessionWriteActions=['login','setup','register','logout','student_context','change_password'];
    if(!in_array($action,$sessionWriteActions,true))session_write_close();
    if ($action === 'bootstrap' && $method === 'GET') reply(['installed'=>$installed,'user'=>$user ? publicUser($user) : null,'access_status'=>$user?teacherAccessStatus($db,$user):'','csrf'=>$_SESSION['csrf']]);
    if ($method !== 'POST' && !in_array($action,['state','owner_dashboard','download','preview','classwork_state','classwork_download','classwork_preview','editor_state','editor_file','bank_state','bank_file_download','bank_file_view','homework_detail','homework_file_download','meeting_state','meeting_redirect','whiteboard_state','whiteboard_document','push_state'],true)) fail('Используйте POST.',405);
    if ($action === 'login' || $action === 'setup') {
        run($db,'DELETE FROM remember_tokens WHERE expires_at < ?',[time()]);
        $remember = $data['remember'] ?? false;
        if (!is_bool($remember)) fail('Некорректная настройка запоминания входа.');
        $ipKey = hash('sha256',$action.':'.($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $attempt = run($db,'SELECT * FROM attempts WHERE key=?',[$ipKey])->fetch();
        if ($attempt && $attempt['until'] > time() && $attempt['count'] >= 10) fail('Слишком много попыток. Повторите через 15 минут.',429);
        run($db,'DELETE FROM attempts WHERE until < ?', [time()]);
        run($db,'INSERT INTO attempts(key,count,until) VALUES(?,1,?) ON CONFLICT(key) DO UPDATE SET count=count+1',[$ipKey,time()+900]);
        $login = strtolower(textValue($data,'login',64,true));
        if (!preg_match('/^[a-z0-9._-]{3,64}$/D',$login)) fail('Логин: от 3 до 64 латинских букв, цифр, точек, дефисов или подчёркиваний.');
        if ($action === 'setup') {
            if ($installed) fail('Первичная настройка уже выполнена.',409);
            $keyPath = $private.'/setup-key.txt';
            $key = is_file($keyPath) ? trim((string)file_get_contents($keyPath)) : '';
            if (strlen($key) < 24 || !hash_equals($key,textValue($data,'setup_key',200,true))) fail('Неверный ключ установки.',403);
            $name = textValue($data,'name',160,true);
            $hash = password_hash(passwordValue($data),PASSWORD_DEFAULT);
            $db->exec('BEGIN IMMEDIATE');
            if ($db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn() > 0) { $db->exec('ROLLBACK'); fail('Настройка уже завершена.',409); }
            run($db,"INSERT INTO users(name,login,password_hash,role) VALUES(?,?,?,'admin')",[$name,$login,$hash]);
            $newOwnerId=(int)$db->lastInsertId();
            run($db,"INSERT INTO app_meta(key,value) VALUES('owner_user_id',?) ON CONFLICT(key) DO NOTHING",[(string)$newOwnerId]);
            run($db,"INSERT OR IGNORE INTO teacher_accounts(teacher_id,access_type) VALUES(?,'owner')",[$newOwnerId]);
            $db->exec('COMMIT');
            @unlink($keyPath);
        }
        $user = run($db,'SELECT * FROM users WHERE login=?',[$login])->fetch();
        $password = $data['password'] ?? '';
        $ok = is_string($password) && strlen($password) <= 72 && password_verify($password,$user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        if (!$user || !$ok || !$user['active']) fail('Неверный логин или пароль.',401);
        run($db,'DELETE FROM attempts WHERE key=?',[$ipKey]);
        session_regenerate_id(true);
        $_SESSION['uid'] = $user['id']; $_SESSION['auth_version'] = $user['auth_version']; $_SESSION['last_seen'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        clearRemember($db,$rememberCookie,$secure);
        if ($remember) issueRemember($db,$user,$rememberCookie,$rememberLifetime,$secure);
        reply(['user'=>publicUser($user),'csrf'=>$_SESSION['csrf']]);
    }
    if ($action === 'register') {
        if (!$installed) fail('Сначала нужно завершить первоначальную настройку сайта.',409);
        $ipKey=hash('sha256','register:'.($_SERVER['REMOTE_ADDR']??'local'));
        run($db,'DELETE FROM attempts WHERE until < ?',[time()]);
        $attempt=run($db,'SELECT count,until FROM attempts WHERE key=?',[$ipKey])->fetch();
        if($attempt&&(int)$attempt['until']>time()&&(int)$attempt['count']>=3)fail('С этого устройства создано слишком много кабинетов. Повторите через час.',429);

        $name=textValue($data,'name',160,true);
        $login=strtolower(textValue($data,'login',64,true));
        if(!preg_match('/^[a-z0-9._-]{3,64}$/D',$login))fail('Логин: от 3 до 64 латинских букв, цифр, точек, дефисов или подчёркиваний.');
        $password=passwordValue($data);
        $confirmation=$data['confirmation']??null;
        if(!is_string($confirmation)||!hash_equals($password,$confirmation))fail('Пароли не совпадают.');
        if(run($db,'SELECT id FROM users WHERE login=?',[$login])->fetch())fail('Этот логин уже занят.');

        $db->exec('BEGIN IMMEDIATE');
        try{
            if(run($db,'SELECT id FROM users WHERE login=?',[$login])->fetch()){
                $db->exec('ROLLBACK');
                fail('Этот логин уже занят.');
            }
            run($db,"INSERT INTO users(name,login,password_hash,role) VALUES(?,?,?,'admin')",[$name,$login,password_hash($password,PASSWORD_DEFAULT)]);
            $userId=(int)$db->lastInsertId();
            run($db,"INSERT INTO teacher_accounts(teacher_id,access_type) VALUES(?,'early_access')",[$userId]);
            run($db,'INSERT INTO attempts(key,count,until) VALUES(?,1,?) ON CONFLICT(key) DO UPDATE SET count=count+1,until=excluded.until',[$ipKey,time()+3600]);
            $db->exec('COMMIT');
        }catch(Throwable $error){
            if($db->inTransaction())$db->exec('ROLLBACK');
            throw $error;
        }
        $user=run($db,'SELECT * FROM users WHERE id=?',[$userId])->fetch();
        session_regenerate_id(true);
        $_SESSION['uid']=$user['id'];
        $_SESSION['auth_version']=$user['auth_version'];
        $_SESSION['last_seen']=time();
        $_SESSION['csrf']=bin2hex(random_bytes(24));
        clearRemember($db,$rememberCookie,$secure);
        issueRemember($db,$user,$rememberCookie,$rememberLifetime,$secure);
        reply(['user'=>publicUser($user),'csrf'=>$_SESSION['csrf']],201);
    }
    if (!$user) fail('Войдите в свой кабинет.',401);
    if ($action === 'push_state') {
        try {
            $keys=pushVapidKeys($private);
            $count=(int)run($db,'SELECT COUNT(*) FROM push_subscriptions WHERE user_id=?',[$user['id']])->fetchColumn();
            reply(['supported'=>true,'public_key'=>$keys['public'],'subscribed'=>$count>0,'csrf'=>$_SESSION['csrf']]);
        } catch (Throwable $error) {
            error_log('Kourage push setup failed: '.$error->getMessage());
            reply(['supported'=>false,'csrf'=>$_SESSION['csrf']]);
        }
    }
    if ($action === 'push_subscribe') {
        $endpoint=textValue($data,'endpoint',2048,true);$p256dh=textValue($data,'p256dh',256,true);$auth=textValue($data,'auth',128,true);
        if(!str_starts_with($endpoint,'https://')||!filter_var($endpoint,FILTER_VALIDATE_URL))fail('Некорректная подписка на уведомления.');
        if(!preg_match('/^[A-Za-z0-9_-]+$/D',$p256dh)||!preg_match('/^[A-Za-z0-9_-]+$/D',$auth))fail('Некорректные ключи уведомлений.');
        $userAgent=substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500);
        run($db,"INSERT INTO push_subscriptions(user_id,endpoint,p256dh,auth,user_agent) VALUES(?,?,?,?,?) ON CONFLICT(endpoint) DO UPDATE SET user_id=excluded.user_id,p256dh=excluded.p256dh,auth=excluded.auth,user_agent=excluded.user_agent,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now')",[$user['id'],$endpoint,$p256dh,$auth,$userAgent]);
        $stale=run($db,'SELECT id FROM push_subscriptions WHERE user_id=? ORDER BY updated_at DESC LIMIT -1 OFFSET 8',[$user['id']])->fetchAll();
        foreach($stale as $subscription)run($db,'DELETE FROM push_subscriptions WHERE id=?',[$subscription['id']]);
        reply(['ok'=>true]);
    }
    if ($action === 'push_unsubscribe') {
        $endpoint=textValue($data,'endpoint',2048,true);
        run($db,'DELETE FROM push_subscriptions WHERE user_id=? AND endpoint=?',[$user['id'],$endpoint]);
        reply(['ok'=>true]);
    }
    if (str_starts_with($action,'whiteboard_')) {
        $boardForUser=function(int $id)use($db,$user):array{
            $board=$user['role']==='admin'?run($db,'SELECT * FROM whiteboards WHERE id=? AND teacher_id=? AND deleted_at IS NULL',[$id,$user['id']])->fetch():run($db,'SELECT * FROM whiteboards WHERE id=? AND student_id=? AND deleted_at IS NULL',[$id,$user['id']])->fetch();
            if(!$board)fail('Доска недоступна.',404);
            return $board;
        };
        $boardEvents=function(int $boardId,int $since)use($db):array{
            $rows=run($db,'SELECT revision,changed_json,removed_json,actor_id FROM whiteboard_changes WHERE board_id=? AND revision>? ORDER BY revision',[$boardId,$since])->fetchAll();
            return array_map(static fn(array $row)=>['revision'=>(int)$row['revision'],'changed'=>json_decode($row['changed_json'],true)?:[],'removed'=>json_decode($row['removed_json'],true)?:[],'actor_id'=>(int)$row['actor_id']],$rows);
        };
        if($action==='whiteboard_state'){
            if($user['role']==='admin'){
                $students=run($db,"SELECT u.id,u.name,u.login,u.active FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL ORDER BY u.active DESC,u.name",[$user['id']])->fetchAll();
                $studentId=filter_input(INPUT_GET,'student_id',FILTER_VALIDATE_INT)?:((int)($students[0]['id']??0));
                if($studentId)requireOwnedStudent($db,$user,(int)$studentId);
                $boards=$studentId?run($db,"SELECT id,student_id,title,provider,created_at,updated_at FROM whiteboards WHERE teacher_id=? AND student_id=? AND deleted_at IS NULL ORDER BY updated_at DESC,id DESC",[$user['id'],$studentId])->fetchAll():[];
                reply(['user'=>publicUser($user),'students'=>$students,'student_id'=>$studentId,'boards'=>$boards,'csrf'=>$_SESSION['csrf']]);
            }
            $contexts=studentContexts($db,$user);$activeTeacherId=activeTeacherId($db,$user);
            $boards=run($db,"SELECT id,student_id,title,provider,created_at,updated_at FROM whiteboards WHERE student_id=? AND teacher_id=? AND deleted_at IS NULL ORDER BY updated_at DESC,id DESC",[$user['id'],$activeTeacherId])->fetchAll();
            reply(['user'=>publicUser($user),'students'=>[],'student_id'=>(int)$user['id'],'boards'=>$boards,'contexts'=>$contexts,'active_teacher_id'=>$activeTeacherId,'csrf'=>$_SESSION['csrf']]);
        }
        if($action==='whiteboard_create'){
            requireAdmin($user);$studentId=idValue($data,'student_id');$title=textValue($data,'title',160,true);
            $student=requireOwnedStudent($db,$user,$studentId,true);
            $boardKey='kourage-'.bin2hex(random_bytes(24));
            run($db,"INSERT INTO whiteboards(teacher_id,student_id,title,board_key,provider) VALUES(?,?,?,?, 'excalidraw')",[$user['id'],$studentId,$title,$boardKey]);
            reply(['board'=>['id'=>(int)$db->lastInsertId(),'student_id'=>$studentId,'title'=>$title,'provider'=>'excalidraw','created_at'=>gmdate('Y-m-d\TH:i:s\Z'),'updated_at'=>gmdate('Y-m-d\TH:i:s\Z')]],201);
        }
        if($action==='whiteboard_update'){
            requireAdmin($user);$id=idValue($data,'id');$title=textValue($data,'title',160,true);
            $board=run($db,'SELECT id FROM whiteboards WHERE id=? AND teacher_id=? AND deleted_at IS NULL',[$id,$user['id']])->fetch();if(!$board)fail('Доска не найдена.',404);
            run($db,"UPDATE whiteboards SET title=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$title,$id]);reply(['ok'=>true]);
        }
        if($action==='whiteboard_delete'){
            requireAdmin($user);$id=idValue($data,'id');$board=run($db,'SELECT id FROM whiteboards WHERE id=? AND teacher_id=? AND deleted_at IS NULL',[$id,$user['id']])->fetch();if(!$board)fail('Доска не найдена.',404);
            run($db,"UPDATE whiteboards SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$id]);reply(['ok'=>true]);
        }
        if($action==='whiteboard_open'){
            $id=idValue($data,'id');
            $board=$boardForUser($id);
            run($db,"UPDATE whiteboards SET updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$id]);
            reply(['id'=>(int)$board['id'],'title'=>$board['title'],'provider'=>$board['provider'],'url'=>'whiteboard-app.html?board='.$id]);
        }
        if($action==='whiteboard_document'){
            $id=filter_input(INPUT_GET,'board',FILTER_VALIDATE_INT);if(!$id)fail('Некорректная доска.');
            $board=$boardForUser((int)$id);if($board['provider']!=='excalidraw')fail('Доска недоступна.',409);
            $hasSince=array_key_exists('since',$_GET);$since=max(0,(int)(filter_input(INPUT_GET,'since',FILTER_VALIDATE_INT)?:0));$revision=(int)$board['sync_revision'];
            $minRevision=(int)(run($db,'SELECT MIN(revision) FROM whiteboard_changes WHERE board_id=?',[$id])->fetchColumn()?:0);
            $reset=!$hasSince||($minRevision>0&&$since<$minRevision-1);
            $records=$reset?array_map(static fn(array $row)=>json_decode($row['record_json'],true),run($db,'SELECT record_json FROM whiteboard_records WHERE board_id=? ORDER BY record_id',[$id])->fetchAll()):[];
            $events=$reset?[]:$boardEvents((int)$id,$since);
            reply(['board'=>['id'=>(int)$board['id'],'title'=>$board['title']],'user'=>publicUser($user),'csrf'=>$_SESSION['csrf'],'revision'=>$revision,'reset'=>$reset,'records'=>$records,'events'=>$events]);
        }
        if($action==='whiteboard_sync'){
            $id=idValue($data,'board_id');$board=$boardForUser($id);if($board['provider']!=='excalidraw')fail('Доска недоступна.',409);
            $since=max(0,(int)($data['since']??0));$changed=$data['changed']??[];$removed=$data['removed']??[];
            if(!is_array($changed)||!is_array($removed)||count($changed)>1500||count($removed)>1500)fail('Слишком много изменений.',413);
            foreach($changed as $record)if(!is_array($record)||!isset($record['id'])||!is_string($record['id'])||strlen($record['id'])>240)fail('Некорректные данные доски.');
            foreach($removed as $recordId)if(!is_string($recordId)||strlen($recordId)>240)fail('Некорректные данные доски.');
            $db->exec('BEGIN IMMEDIATE');try{
                $current=(int)run($db,'SELECT sync_revision FROM whiteboards WHERE id=?',[$id])->fetchColumn();$revision=$current+1;
                $acceptedChanged=[];
                foreach($changed as $record){
                    $accept=true;
                    if(str_starts_with($record['id'],'element:')&&isset($record['data'])&&is_array($record['data'])){
                        $existingJson=run($db,'SELECT record_json FROM whiteboard_records WHERE board_id=? AND record_id=?',[$id,$record['id']])->fetchColumn();
                        if($existingJson!==false){
                            $existing=json_decode((string)$existingJson,true);
                            $incomingVersion=(int)($record['data']['version']??0);
                            $existingVersion=(int)($existing['data']['version']??0);
                            $incomingDeleted=!empty($record['data']['isDeleted']);
                            $existingDeleted=!empty($existing['data']['isDeleted']);
                            if($incomingVersion<$existingVersion||($incomingVersion===$existingVersion&&$existingDeleted&&!$incomingDeleted))$accept=false;
                        }
                    }
                    if(!$accept)continue;
                    run($db,'INSERT INTO whiteboard_records(board_id,record_id,record_json,updated_revision) VALUES(?,?,?,?) ON CONFLICT(board_id,record_id) DO UPDATE SET record_json=excluded.record_json,updated_revision=excluded.updated_revision',[$id,$record['id'],json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$revision]);
                    $acceptedChanged[]=$record;
                }
                foreach($removed as $recordId)run($db,'DELETE FROM whiteboard_records WHERE board_id=? AND record_id=?',[$id,$recordId]);
                run($db,'INSERT INTO whiteboard_changes(board_id,revision,changed_json,removed_json,actor_id,created_at) VALUES(?,?,?,?,?,?)',[$id,$revision,json_encode(array_values($acceptedChanged),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),json_encode(array_values($removed),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$user['id'],time()]);
                run($db,"UPDATE whiteboards SET sync_revision=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$revision,$id]);
                if($revision%100===0)run($db,'DELETE FROM whiteboard_changes WHERE board_id=? AND revision<?',[$id,max(1,$revision-500)]);
                $events=$boardEvents($id,$since);$db->exec('COMMIT');
            }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
            reply(['revision'=>$revision,'events'=>$events]);
        }
        if($action==='whiteboard_presence'){
            $id=idValue($data,'board_id');$board=$boardForUser($id);if($board['provider']!=='excalidraw')fail('Доска недоступна.',409);
            $presence=$data['presence']??null;if(!is_array($presence))fail('Некорректное присутствие.');
            $encoded=json_encode($presence,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if(strlen($encoded)>50000)fail('Слишком много данных присутствия.',413);
            $presenceDirectory=$private.'/whiteboard-presence';
            if(!is_dir($presenceDirectory)&&!@mkdir($presenceDirectory,0700,true)&&!is_dir($presenceDirectory))fail('Не удалось обновить курсор.',503);
            $ownPath=$presenceDirectory.'/'.$id.'-'.(int)$user['id'].'.json';
            $ownHandle=@fopen($ownPath,'c');if(!$ownHandle)fail('Не удалось обновить курсор.',503);
            try{
                if(!flock($ownHandle,LOCK_EX))fail('Не удалось обновить курсор.',503);
                $payload=json_encode(['last_seen'=>time(),'user_id'=>(int)$user['id'],'presence'=>$presence],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                ftruncate($ownHandle,0);rewind($ownHandle);fwrite($ownHandle,$payload);fflush($ownHandle);flock($ownHandle,LOCK_UN);
            }finally{fclose($ownHandle);}
            @chmod($ownPath,0600);$peers=[];$cutoff=time()-10;
            foreach(glob($presenceDirectory.'/'.$id.'-*.json')?:[] as $peerPath){
                if($peerPath===$ownPath)continue;$peerHandle=@fopen($peerPath,'r');if(!$peerHandle)continue;
                $peerRaw='';try{if(flock($peerHandle,LOCK_SH)){$peerRaw=stream_get_contents($peerHandle)?:'';flock($peerHandle,LOCK_UN);}}finally{fclose($peerHandle);}
                $peer=json_decode($peerRaw,true);if(!is_array($peer)||($peer['last_seen']??0)<$cutoff){@unlink($peerPath);continue;}
                if(is_array($peer['presence']??null))$peers[]=['user_id'=>(int)($peer['user_id']??0),'presence'=>$peer['presence']];
            }
            reply(['peers'=>$peers]);
        }
        fail('Неизвестное действие.',404);
    }
    if (str_starts_with($action,'meeting_')) {
        run($db,"UPDATE meetings SET status='ended',ended_at=COALESCE(ended_at,strftime('%Y-%m-%dT%H:%M:%SZ','now')) WHERE status='active' AND expires_at<=?",[time()]);
        if($action==='meeting_state'){
            if($user['role']==='admin'){
                $students=run($db,"SELECT u.id,u.name,u.login,u.active FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL ORDER BY u.active DESC,u.name",[$user['id']])->fetchAll();
                $meetings=run($db,"SELECT m.id,m.student_id,m.status,m.expires_at,m.created_at,m.host_ready_at,u.name AS student_name FROM meetings m JOIN users u ON u.id=m.student_id WHERE m.teacher_id=? AND m.status='active' ORDER BY m.created_at DESC",[$user['id']])->fetchAll();
                reply(['user'=>publicUser($user),'students'=>$students,'meetings'=>$meetings,'configured'=>true,'csrf'=>$_SESSION['csrf']]);
            }
            $meeting=run($db,"SELECT m.id,m.status,m.expires_at,m.created_at,m.host_ready_at,u.name AS teacher_name FROM meetings m JOIN users u ON u.id=m.teacher_id WHERE m.student_id=? AND m.teacher_id=? AND m.status='active' AND m.host_ready_at IS NOT NULL ORDER BY m.id DESC LIMIT 1",[$user['id'],activeTeacherId($db,$user)])->fetch()?:null;
            reply(['user'=>publicUser($user),'students'=>[],'meetings'=>$meeting?[$meeting]:[],'configured'=>true,'csrf'=>$_SESSION['csrf']]);
        }
        if($action==='meeting_create'){
            requireAdmin($user);$studentId=idValue($data,'student_id');
            $student=requireOwnedStudent($db,$user,$studentId,true);
            $existing=run($db,"SELECT id,student_id,status,expires_at,created_at,host_ready_at FROM meetings WHERE teacher_id=? AND student_id=? AND status='active' ORDER BY id DESC LIMIT 1",[$user['id'],$studentId])->fetch();if($existing)reply(['meeting'=>$existing,'created'=>false]);
            $roomName='Kourage'.bin2hex(random_bytes(16));$expires=time()+6*60*60;
            $roomUrl='https://meet.jit.si/'.rawurlencode($roomName);
            run($db,'INSERT INTO meetings(teacher_id,student_id,room_name,room_url,expires_at) VALUES(?,?,?,?,?)',[$user['id'],$studentId,$roomName,$roomUrl,$expires]);
            $meetingId=(int)$db->lastInsertId();
            reply(['meeting'=>['id'=>$meetingId,'student_id'=>$studentId,'student_name'=>$student['name'],'status'=>'active','expires_at'=>$expires,'created_at'=>gmdate('Y-m-d\TH:i:s\Z'),'host_ready_at'=>null],'created'=>true],201);
        }
        if($action==='meeting_redirect'){
            $id=idValue($_GET,'id');
            $meeting=$user['role']==='admin'?run($db,"SELECT room_url FROM meetings WHERE id=? AND teacher_id=? AND status='active' AND expires_at>?",[$id,$user['id'],time()])->fetch():run($db,"SELECT room_url FROM meetings WHERE id=? AND student_id=? AND status='active' AND expires_at>? AND host_ready_at IS NOT NULL",[$id,$user['id'],time()])->fetch();
            if(!$meeting)fail('Встреча завершена или недоступна.',404);
            header('Location: '.$meeting['room_url'],true,302);exit;
        }
        if($action==='meeting_join'){
            $id=idValue($data,'id');
            $meeting=$user['role']==='admin'
                ?run($db,"SELECT * FROM meetings WHERE id=? AND teacher_id=? AND status='active' AND expires_at>?",[$id,$user['id'],time()])->fetch()
                :run($db,"SELECT * FROM meetings WHERE id=? AND student_id=? AND status='active' AND expires_at>? AND host_ready_at IS NOT NULL",[$id,$user['id'],time()])->fetch();
            if(!$meeting)fail($user['role']==='admin'?'Встреча завершена или недоступна.':'Преподаватель ещё не подключился к звонку.',409);
            reply(['id'=>(int)$meeting['id'],'room_name'=>$meeting['room_name'],'display_name'=>$user['name'],'is_host'=>$user['role']==='admin','expires_at'=>min((int)$meeting['expires_at'],time()+4*60*60)]);
        }
        if($action==='meeting_host_ready'){
            requireAdmin($user);$id=idValue($data,'id');
            $meeting=run($db,"SELECT m.*,s.name AS student_name FROM meetings m JOIN users s ON s.id=m.student_id WHERE m.id=? AND m.teacher_id=? AND m.status='active' AND m.expires_at>?",[$id,$user['id'],time()])->fetch();
            if(!$meeting)fail('Встреча завершена или недоступна.',404);
            if($meeting['host_ready_at']===null){
                run($db,'UPDATE meetings SET host_ready_at=? WHERE id=?',[time(),$id]);
                pushNotifyUser($db,$private,(int)$meeting['student_id'],'Звонок начался',$user['name'].' уже в комнате и приглашает тебя на занятие.','/meeting.html','meeting-'.$id);
            }
            reply(['ok'=>true,'host_ready_at'=>(int)($meeting['host_ready_at']??time())]);
        }
        if($action==='meeting_end'){
            requireAdmin($user);$id=idValue($data,'id');$meeting=run($db,"SELECT * FROM meetings WHERE id=? AND teacher_id=? AND status='active'",[$id,$user['id']])->fetch();if(!$meeting)fail('Активная встреча не найдена.',404);
            run($db,"UPDATE meetings SET status='ended',ended_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$id]);reply(['ok'=>true]);
        }
        fail('Неизвестное действие.',404);
    }
    if (in_array($action,['upload','download','preview','remove_attachment'],true)) {
        $attachment = null;
        if ($action !== 'upload') {
            $attachment = run($db,'SELECT * FROM attachments WHERE id=? AND deleted=0',[idValue(in_array($action,['download','preview'],true) ? $_GET : $data,'id')])->fetch();
            if (!$attachment) fail('Файл не найден.',404);
        }
        $taskId = $attachment ? (int)$attachment['task_id'] : idValue($data,'task_id');
        $task = $user['role'] === 'admin'
            ? run($db,"SELECT t.* FROM tasks t JOIN users s ON s.id=t.student_id WHERE t.id=? AND t.teacher_id=? AND t.deleted_at IS NULL AND s.deleted_at IS NULL",[$taskId,$user['id']])->fetch()
            : run($db,'SELECT * FROM tasks WHERE id=? AND student_id=? AND deleted_at IS NULL',[$taskId,$user['id']])->fetch();
        if (!$task) fail('Файл или задание не найдено.',404);
        $directory = $private.'/uploads';
        if ($action === 'download') {
            $path = $directory.'/'.$attachment['storage_name'];
            if (!is_file($path)) fail('Файл отсутствует на сервере. Обратитесь к преподавателю.',404);
            header('Content-Type: application/octet-stream');
            header("Content-Disposition: attachment; filename=download; filename*=UTF-8''".rawurlencode($attachment['name']));
            header('Content-Length: '.filesize($path));
            header('Content-Security-Policy: sandbox');
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close(); readfile($path); exit;
        }
        if($action==='preview'){
            $path=$directory.'/'.$attachment['storage_name'];$ext=strtolower(pathinfo($attachment['name'],PATHINFO_EXTENSION));
            $previewable=['txt','csv','md','py','js','ts','jsx','tsx','html','css','json','xml','yaml','yml','sql','java','c','cpp','h','hpp','cs','go','rs','php','sh','ini','toml'];
            if(!in_array($ext,$previewable,true))fail('Этот формат можно скачать, но нельзя открыть в просмотрщике.',415);
            if(!is_file($path))fail('Файл отсутствует на сервере. Обратитесь к преподавателю.',404);
            $size=filesize($path);if($size===false||$size>2*1024*1024)fail('Для просмотра файл должен быть не больше 2 МБ.',413);
            $content=file_get_contents($path);if($content===false||!preg_match('//u',$content))fail('Файл не является текстовым.',415);
            reply(['id'=>(int)$attachment['id'],'name'=>$attachment['name'],'path'=>$attachment['relative_path']?:$attachment['name'],'extension'=>$ext,'size'=>$size,'content'=>$content]);
        }
        $kind = $attachment ? $attachment['kind'] : textValue($data,'kind',20,true);
        if (!in_array($kind,['material','solution'],true)) fail('Некорректный тип файла.');
        if ($kind === 'material') requireAdmin($user);
        else if ($user['role'] !== 'student' || !in_array($task['status'],['assigned','revision'],true)) fail('Изменять файлы решения можно до отправки или при доработке.',403);
        if ($action === 'remove_attachment') {
            $changed = $kind === 'solution'
                ? run($db,"UPDATE attachments SET deleted=1 WHERE id=? AND EXISTS (SELECT 1 FROM tasks WHERE id=? AND status IN ('assigned','revision'))",[$attachment['id'],$taskId])
                : run($db,'UPDATE attachments SET deleted=1 WHERE id=?',[$attachment['id']]);
            if (!$changed->rowCount()) fail('Работа уже отправлена. Обновите страницу.',409);
            reply(['ok'=>true]);
        }
        $file = $_FILES['file'] ?? null;
        if (!$file || !is_array($file) || is_array($file['error'] ?? null)) fail('Выберите файл. Если файл выбран, проверьте лимиты загрузки PHP на хостинге.',413);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) fail('Файл не загружен. Проверьте размер файла и лимиты upload_max_filesize и post_max_size на хостинге.',413);
        $name = basename(str_replace('\\','/',(string)$file['name']));
        if ($name === '' || strlen($name)>240 || preg_match('/[\x00-\x1F\x7F]/',$name) || !preg_match('//u',$name)) fail('Слишком длинное или некорректное имя файла.');
        $ext = strtolower(pathinfo($name,PATHINFO_EXTENSION));
        $allowed=['xlsx','xls','ods','csv','txt','md','py','js','ts','jsx','tsx','html','css','json','xml','yaml','yml','sql','java','c','cpp','h','hpp','cs','go','rs','php','sh','ini','toml'];
        if (!in_array($ext,$allowed,true)) fail('Этот тип файла не поддерживается.');
        $relative=textValue($data,'path',500);if($relative==='')$relative=$name;$relative=str_replace('\\','/',$relative);
        if(str_starts_with($relative,'/')||str_contains($relative,'//')||basename($relative)!==$name)fail('Некорректный путь файла.');
        foreach(explode('/',$relative) as $segment)if($segment===''||$segment==='.'||$segment==='..')fail('Некорректный путь файла.');
        $size = filesize($file['tmp_name']);
        if ($size === false || $size > 10*1024*1024) fail('Максимальный размер файла: 10 МБ.',413);
        if (!is_dir($directory) && !mkdir($directory,0700,true)) fail('Не удалось создать папку для файлов.',503);
        $storage = bin2hex(random_bytes(24)).'.bin'; $path = $directory.'/'.$storage;
        $db->exec('BEGIN IMMEDIATE');
        try {
            // Publishing the same path again updates that file instead of creating duplicates.
            if ($kind === 'material') run($db,'UPDATE attachments SET deleted=1 WHERE task_id=? AND kind=? AND relative_path=? AND deleted=0',[$taskId,$kind,$relative]);
            if ((int)run($db,'SELECT COUNT(*) FROM attachments WHERE task_id=? AND kind=? AND deleted=0',[$taskId,$kind])->fetchColumn() >= 20) {
                $db->exec('ROLLBACK'); fail('Не более 20 файлов одного типа на задание. Уберите лишние вложения.');
            }
            // Recheck after locking: a review can arrive while the upload is in progress.
            $current = run($db,'SELECT status FROM tasks WHERE id=?',[$taskId])->fetchColumn();
            if ($kind === 'solution' && !in_array($current,['assigned','revision'],true)) { $db->exec('ROLLBACK'); fail('Работа уже отправлена. Обновите страницу.',409); }
            if (!move_uploaded_file($file['tmp_name'],$path)) throw new RuntimeException('Cannot move uploaded file');
            chmod($path,0600);
            run($db,'INSERT INTO attachments(task_id,uploader_id,kind,name,storage_name,size,relative_path) VALUES(?,?,?,?,?,?,?)',[$taskId,$user['id'],$kind,$name,$storage,$size,$relative]);
            $id=(int)$db->lastInsertId(); $db->exec('COMMIT');
        } catch (Throwable $error) { $db->exec('ROLLBACK'); if (is_file($path)) unlink($path); throw $error; }
        reply(['id'=>$id,'name'=>$name,'path'=>$relative,'size'=>$size],201);
    }
    if (str_starts_with($action,'editor_')) {
        $editable=['','txt','csv','md','py','js','ts','jsx','tsx','html','css','json','xml','yaml','yml','sql','java','c','cpp','h','hpp','cs','go','rs','php','sh','ini','toml'];
        $editorSource=$method==='GET'?$_GET:$data;
        $studentId=$user['role']==='admin'?(isset($editorSource['student_id'])?idValue($editorSource,'student_id'):0):(int)$user['id'];
        if($user['role']==='admin'&&$studentId===0&&$action==='editor_state')$studentId=(int)(run($db,"SELECT u.id FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.role='student' AND st.teacher_id=? AND u.active=1 AND u.deleted_at IS NULL ORDER BY u.name LIMIT 1",[$user['id']])->fetchColumn()?:0);
        if($user['role']==='admin'&&$studentId)requireOwnedStudent($db,$user,$studentId,true);
        if($user['role']==='student'&&$studentId&&!run($db,"SELECT id FROM users WHERE id=? AND role='student' AND active=1 AND deleted_at IS NULL",[$studentId])->fetch())fail('Активный ученик не найден.',404);
        $editorTeacherId=activeTeacherId($db,$user);
        $directory=$private.'/classwork_uploads';
        if($action==='editor_state'){
            $students=$user['role']==='admin'?run($db,"SELECT u.id,u.name,u.login,u.active FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL ORDER BY u.active DESC,u.name",[$user['id']])->fetchAll():[];
            $files=$studentId?run($db,'SELECT id,student_id,name,relative_path,size,revision,updated_at,created_at FROM classwork_files WHERE student_id=? AND teacher_id=? AND deleted=0 ORDER BY relative_path',[$studentId,$editorTeacherId])->fetchAll():[];
            $presence=$studentId?run($db,"SELECT p.user_id,p.file_id,p.cursor_start,p.cursor_end,p.last_seen,u.name,u.role FROM editor_presence_context p JOIN users u ON u.id=p.user_id WHERE p.student_id=? AND p.teacher_id=? AND p.last_seen>=? ORDER BY u.role,u.name",[$studentId,$editorTeacherId,time()-45])->fetchAll():[];
            reply(['user'=>publicUser($user),'students'=>$students,'student_id'=>$studentId,'files'=>$files,'presence'=>$presence,'assignment'=>$studentId?editorAssignment($db,$studentId,$editorTeacherId):null,'csrf'=>$_SESSION['csrf']]);
        }
        if(!$studentId)fail('Сначала выберите ученика.',400);
        if($action==='editor_file'){
            $record=run($db,'SELECT * FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[idValue($_GET,'id'),$studentId,$editorTeacherId])->fetch();
            if(!$record)fail('Файл не найден.',404);$ext=strtolower(pathinfo($record['name'],PATHINFO_EXTENSION));if(!in_array($ext,$editable,true))fail('Этот файл нельзя редактировать в браузере.',415);
            $path=$directory.'/'.$record['storage_name'];if(!is_file($path))fail('Файл отсутствует на сервере.',404);$size=filesize($path);if($size===false||$size>5*1024*1024)fail('В редакторе можно открыть текстовый файл не больше 5 МБ.',413);$content=file_get_contents($path);if($content===false||!preg_match('//u',$content))fail('Файл не является текстовым.',415);
            reply(['id'=>(int)$record['id'],'student_id'=>(int)$record['student_id'],'name'=>$record['name'],'path'=>$record['relative_path'],'content'=>$content,'revision'=>(int)$record['revision'],'updated_at'=>$record['updated_at']]);
        }
        if($action==='editor_presence'){
            $fileId=isset($data['file_id'])&&$data['file_id']!==null?(int)$data['file_id']:null;if($fileId!==null&&$fileId<1)fail('Некорректный файл.');
            if($fileId&&!run($db,'SELECT id FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$fileId,$studentId,$editorTeacherId])->fetch())fail('Файл не найден.',404);
            $cursorStart=max(0,min(5*1024*1024,(int)($data['cursor_start']??0)));$cursorEnd=max($cursorStart,min(5*1024*1024,(int)($data['cursor_end']??$cursorStart)));
            run($db,'INSERT INTO editor_presence_context(student_id,teacher_id,user_id,file_id,cursor_start,cursor_end,last_seen) VALUES(?,?,?,?,?,?,?) ON CONFLICT(student_id,teacher_id,user_id) DO UPDATE SET file_id=excluded.file_id,cursor_start=excluded.cursor_start,cursor_end=excluded.cursor_end,last_seen=excluded.last_seen WHERE editor_presence_context.file_id IS NOT excluded.file_id OR editor_presence_context.cursor_start<>excluded.cursor_start OR editor_presence_context.cursor_end<>excluded.cursor_end OR editor_presence_context.last_seen<excluded.last_seen-3',[$studentId,$editorTeacherId,$user['id'],$fileId,$cursorStart,$cursorEnd,time()]);
            $presence=run($db,"SELECT p.user_id,p.file_id,p.cursor_start,p.cursor_end,p.last_seen,u.name,u.role FROM editor_presence_context p JOIN users u ON u.id=p.user_id WHERE p.student_id=? AND p.teacher_id=? AND p.last_seen>=? ORDER BY u.role,u.name",[$studentId,$editorTeacherId,time()-45])->fetchAll();
            reply(['presence'=>$presence]);
        }
        if($action==='editor_sync'){
            $fileId=idValue($data,'file_id');$known=max(0,(int)($data['revision']??0));
            $record=run($db,'SELECT * FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$fileId,$studentId,$editorTeacherId])->fetch();if(!$record)fail('Файл не найден.',404);
            $cursorStart=max(0,min(5*1024*1024,(int)($data['cursor_start']??0)));$cursorEnd=max(0,min(5*1024*1024,(int)($data['cursor_end']??$cursorStart)));
            run($db,'INSERT INTO editor_presence_context(student_id,teacher_id,user_id,file_id,cursor_start,cursor_end,last_seen) VALUES(?,?,?,?,?,?,?) ON CONFLICT(student_id,teacher_id,user_id) DO UPDATE SET file_id=excluded.file_id,cursor_start=excluded.cursor_start,cursor_end=excluded.cursor_end,last_seen=excluded.last_seen WHERE editor_presence_context.file_id IS NOT excluded.file_id OR editor_presence_context.cursor_start<>excluded.cursor_start OR editor_presence_context.cursor_end<>excluded.cursor_end OR editor_presence_context.last_seen<excluded.last_seen-3',[$studentId,$editorTeacherId,$user['id'],$fileId,$cursorStart,$cursorEnd,time()]);
            if(array_key_exists('content',$data)){
                $content=$data['content'];if(!is_string($content)||strlen($content)>5*1024*1024||!preg_match('//u',$content))fail('Код должен быть текстом не больше 5 МБ.');$expected=(int)($data['expected_revision']??0);
                $db->exec('BEGIN IMMEDIATE');try{$record=run($db,'SELECT * FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$fileId,$studentId,$editorTeacherId])->fetch();if(!$record){$db->exec('ROLLBACK');fail('Файл не найден.',404);}if((int)$record['revision']!==$expected){$path=$directory.'/'.$record['storage_name'];$remote=is_file($path)?file_get_contents($path):false;$db->exec('ROLLBACK');if($remote===false)fail('Файл отсутствует на сервере.',404);reply(['error'=>'Файл уже изменён другим участником.','content'=>$remote,'revision'=>(int)$record['revision']],409);}
                    $ext=strtolower(pathinfo($record['name'],PATHINFO_EXTENSION));if(!in_array($ext,$editable,true)){$db->exec('ROLLBACK');fail('Этот файл нельзя редактировать в браузере.',415);}$path=$directory.'/'.$record['storage_name'];$temp=tempnam($directory,'edit-');if($temp===false||file_put_contents($temp,$content,LOCK_EX)===false){if($temp)@unlink($temp);$db->exec('ROLLBACK');fail('Не удалось сохранить файл.',503);}chmod($temp,0600);if(!rename($temp,$path)){@unlink($temp);$db->exec('ROLLBACK');fail('Не удалось заменить файл.',503);}run($db,"UPDATE classwork_files SET uploader_id=?,size=?,revision=revision+1,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$user['id'],strlen($content),$fileId]);$db->exec('COMMIT');$known=$expected+1;
                }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
            }
            $latest=run($db,'SELECT revision,updated_at FROM classwork_files WHERE id=?',[$fileId])->fetch();$payload=['ok'=>true,'revision'=>(int)$latest['revision'],'updated_at'=>$latest['updated_at']];
            if((int)$latest['revision']>$known){$path=$directory.'/'.$record['storage_name'];$remote=is_file($path)?file_get_contents($path):false;if($remote===false)fail('Файл отсутствует на сервере.',404);$payload['content']=$remote;}
            $payload['presence']=run($db,"SELECT p.user_id,p.file_id,p.cursor_start,p.cursor_end,p.last_seen,u.name,u.role FROM editor_presence_context p JOIN users u ON u.id=p.user_id WHERE p.student_id=? AND p.teacher_id=? AND p.last_seen>=? ORDER BY u.role,u.name",[$studentId,$editorTeacherId,time()-15])->fetchAll();
            $activeRun=run($db,"SELECT r.student_id,r.file_id,r.run_id,r.runner_id,r.status,r.stdin,r.output,r.updated_at,u.name AS runner_name FROM editor_runs_context r JOIN users u ON u.id=r.runner_id WHERE r.student_id=? AND r.teacher_id=?",[$studentId,$editorTeacherId])->fetch()?:null;
            if($activeRun){$activeRun['output_size']=strlen((string)$activeRun['output']);if(isset($data['known_run_id'],$data['known_run_status'],$data['known_run_output_size'])&&hash_equals((string)$activeRun['run_id'],(string)$data['known_run_id'])&&(string)$activeRun['status']===(string)$data['known_run_status']&&(int)$activeRun['output_size']===(int)$data['known_run_output_size'])unset($activeRun['output']);}
            $payload['run']=$activeRun;
            $payload['assignment']=editorAssignment($db,$studentId,$editorTeacherId);
            reply($payload);
        }
        if($action==='editor_assignment_save'){
            requireAdmin($user);
            $bankItemId=null;$title='';$prompt='';$answer='';$explanation='';
            if(!empty($data['bank_item_id'])){
                $bankItemId=idValue($data,'bank_item_id');
                $item=run($db,"SELECT q.id,q.title,q.prompt,q.correct_answer,q.explanation FROM question_bank q JOIN users u ON u.id=q.teacher_id WHERE q.id=? AND q.deleted_at IS NULL AND u.active=1 AND u.deleted_at IS NULL",[$bankItemId])->fetch();
                if(!$item)fail('Задание банка не найдено.',404);
                $title=$item['title'];$prompt=$item['prompt'];$answer=$item['correct_answer'];$explanation=$item['explanation'];
            }else{
                $title=textValue($data,'title',250);$prompt=textValue($data,'prompt',30000,true);$answer=textValue($data,'correct_answer',5000);$explanation=textValue($data,'explanation',15000);
            }
            run($db,"INSERT INTO editor_assignments_context(student_id,teacher_id,bank_item_id,title,prompt,correct_answer,explanation) VALUES(?,?,?,?,?,?,?) ON CONFLICT(student_id,teacher_id) DO UPDATE SET bank_item_id=excluded.bank_item_id,title=excluded.title,prompt=excluded.prompt,correct_answer=excluded.correct_answer,explanation=excluded.explanation,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now')",[$studentId,$user['id'],$bankItemId,$title,$prompt,$answer,$explanation]);
            reply(['ok'=>true,'assignment'=>editorAssignment($db,$studentId,$editorTeacherId)]);
        }
        if($action==='editor_assignment_delete'){
            requireAdmin($user);run($db,'DELETE FROM editor_assignments_context WHERE student_id=? AND teacher_id=?',[$studentId,$user['id']]);reply(['ok'=>true]);
        }
        if($action==='editor_assignment_export'){
            requireAdmin($user);
            $fileId=idValue($data,'file_id');$sourceFileId=idValue($data,'source_file_id');
            if($fileId===$sourceFileId)fail('Выберите отдельный файл для сохранения.');
            $expected=filter_var($data['expected_revision']??null,FILTER_VALIDATE_INT);
            $sourceExpected=filter_var($data['source_expected_revision']??null,FILTER_VALIDATE_INT);
            if($expected===false||$expected<1||$sourceExpected===false||$sourceExpected<1)fail('Некорректная версия файла.');
            $task=run($db,'SELECT title,prompt FROM editor_assignments_context WHERE student_id=? AND teacher_id=?',[$studentId,$editorTeacherId])->fetch();
            if(!$task)fail('Сначала добавьте задание к занятию.',404);
            $filesChanged=false;
            $db->exec('BEGIN IMMEDIATE');
            try{
                $record=run($db,'SELECT * FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$fileId,$studentId,$editorTeacherId])->fetch();
                $source=run($db,'SELECT * FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$sourceFileId,$studentId,$editorTeacherId])->fetch();
                if(!$record||!$source){$db->exec('ROLLBACK');fail('Один из файлов больше недоступен.',404);}
                if((int)$record['revision']!==(int)$expected||(int)$source['revision']!==(int)$sourceExpected){$db->exec('ROLLBACK');fail('Файл уже изменён другим участником. Откройте выбор файла ещё раз.',409);}
                foreach([$record,$source] as $item){$ext=strtolower(pathinfo($item['name'],PATHINFO_EXTENSION));if(!in_array($ext,$editable,true)){$db->exec('ROLLBACK');fail('Этот файл нельзя изменить в редакторе.',415);}}
                if(!is_dir($directory)){$db->exec('ROLLBACK');fail('Папка файлов недоступна.',503);}
                $path=$directory.'/'.$record['storage_name'];$sourcePath=$directory.'/'.$source['storage_name'];
                $existing=is_file($path)?file_get_contents($path):false;$code=is_file($sourcePath)?file_get_contents($sourcePath):false;
                if($existing===false||$code===false){$db->exec('ROLLBACK');fail('Не удалось прочитать файл.',503);}
                $addition=rtrim((string)$task['prompt']);$trimmedCode=ltrim($code,"\r\n");
                if($trimmedCode!=='')$addition.=($addition!==''?"\n\n":'').$trimmedCode;
                $content=$existing;
                if($addition!==''){
                    if($content!==''&&!str_ends_with($content,"\n"))$content.="\n";
                    if($content!==''&&!str_ends_with($content,"\n\n"))$content.="\n";
                    $content.=$addition;
                }
                if(strlen($content)>5*1024*1024){$db->exec('ROLLBACK');fail('После добавления файл превысит 5 МБ.',413);}
                $targetTemp=tempnam($directory,'export-');$sourceTemp=tempnam($directory,'clear-');
                if($targetTemp===false||$sourceTemp===false||file_put_contents($targetTemp,$content,LOCK_EX)===false||file_put_contents($sourceTemp,'',LOCK_EX)===false){
                    if($targetTemp)@unlink($targetTemp);if($sourceTemp)@unlink($sourceTemp);$db->exec('ROLLBACK');fail('Не удалось подготовить файлы.',503);
                }
                chmod($targetTemp,0600);chmod($sourceTemp,0600);
                if(!rename($targetTemp,$path)){@unlink($targetTemp);@unlink($sourceTemp);$db->exec('ROLLBACK');fail('Не удалось дополнить файл.',503);}
                if(!rename($sourceTemp,$sourcePath)){@unlink($sourceTemp);file_put_contents($path,$existing,LOCK_EX);$db->exec('ROLLBACK');fail('Не удалось очистить файл с кодом.',503);}
                $filesChanged=true;
                run($db,"UPDATE classwork_files SET uploader_id=?,size=?,revision=revision+1,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$user['id'],strlen($content),$fileId]);
                run($db,"UPDATE classwork_files SET uploader_id=?,size=0,revision=revision+1,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$user['id'],$sourceFileId]);
                run($db,"UPDATE editor_assignments_context SET bank_item_id=NULL,correct_answer='',explanation='',updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE student_id=? AND teacher_id=?",[$studentId,$editorTeacherId]);
                $revision=(int)$expected+1;$sourceRevision=(int)$sourceExpected+1;
                $db->exec('COMMIT');
            }catch(Throwable $error){
                if($db->inTransaction())$db->exec('ROLLBACK');
                if($filesChanged){file_put_contents($path,$existing,LOCK_EX);file_put_contents($sourcePath,$code,LOCK_EX);}
                throw $error;
            }
            reply(['ok'=>true,'id'=>$fileId,'revision'=>$revision,'size'=>strlen($content),'source_id'=>$sourceFileId,'source_revision'=>$sourceRevision,'assignment'=>editorAssignment($db,$studentId,$editorTeacherId)]);
        }
        if($action==='editor_run_start'){
            $fileId=idValue($data,'file_id');$record=run($db,'SELECT id,name FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$fileId,$studentId,$editorTeacherId])->fetch();if(!$record||strtolower(pathinfo($record['name'],PATHINFO_EXTENSION))!=='py')fail('Выберите Python-файл.',400);
            $stdin='';$runId=bin2hex(random_bytes(16));
            run($db,"INSERT INTO editor_runs_context(student_id,teacher_id,file_id,run_id,runner_id,status,stdin,output,updated_at) VALUES(?,?,?,?,?,'running',?,'',?) ON CONFLICT(student_id,teacher_id) DO UPDATE SET file_id=excluded.file_id,run_id=excluded.run_id,runner_id=excluded.runner_id,status='running',stdin=excluded.stdin,output='',updated_at=excluded.updated_at",[$studentId,$editorTeacherId,$fileId,$runId,$user['id'],$stdin,time()]);
            reply(['run_id'=>$runId,'file_id'=>$fileId,'runner_id'=>(int)$user['id'],'runner_name'=>$user['name'],'status'=>'running','stdin'=>$stdin,'output'=>'','output_size'=>0,'updated_at'=>time()]);
        }
        if($action==='editor_run_update'){
            $runId=$data['run_id']??'';$status=$data['status']??'running';$output=$data['output']??'';if(!is_string($runId)||!preg_match('/^[a-f0-9]{32}$/D',$runId)||!in_array($status,['running','done','error'],true)||!is_string($output)||strlen($output)>4000000)fail('Результат запуска слишком большой. Уменьшите объём вывода или сложность рисунка.',413);
            $changed=run($db,'UPDATE editor_runs_context SET status=?,output=?,updated_at=? WHERE student_id=? AND teacher_id=? AND run_id=? AND runner_id=?',[$status,$output,time(),$studentId,$editorTeacherId,$runId,$user['id']])->rowCount();if(!$changed)fail('Этот запуск уже завершён или заменён.',409);reply(['ok'=>true]);
        }
        if($action==='editor_run_stop'){
            $runId=$data['run_id']??'';if(!is_string($runId)||!preg_match('/^[a-f0-9]{32}$/D',$runId))fail('Некорректный запуск.');run($db,"UPDATE editor_runs_context SET status='stopped',updated_at=? WHERE student_id=? AND teacher_id=? AND run_id=? AND status='running'",[time(),$studentId,$editorTeacherId,$runId]);reply(['ok'=>true]);
        }
        if($action==='editor_create'){
            $relative=textValue($data,'path',500,true);$relative=str_replace('\\','/',$relative);if(str_starts_with($relative,'/')||str_contains($relative,'//'))fail('Некорректный путь файла.');foreach(explode('/',$relative) as $segment)if($segment===''||$segment==='.'||$segment==='..'||preg_match('/[\x00-\x1F\x7F]/',$segment))fail('Некорректный путь файла.');
            $name=basename($relative);$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));if(!in_array($ext,$editable,true))fail('Создай текстовый файл, например main.py или notes.txt.');
            if(run($db,'SELECT id FROM classwork_files WHERE student_id=? AND teacher_id=? AND relative_path=? AND deleted=0',[$studentId,$editorTeacherId,$relative])->fetch())fail('Файл с таким именем уже существует.',409);
            if((int)run($db,'SELECT COUNT(*) FROM classwork_files WHERE student_id=? AND teacher_id=? AND deleted=0',[$studentId,$editorTeacherId])->fetchColumn()>=200)fail('В папке ученика может быть не больше 200 файлов.');
            if(!is_dir($directory)&&!mkdir($directory,0700,true))fail('Не удалось создать папку для файлов.',503);$storage=bin2hex(random_bytes(24)).'.bin';$path=$directory.'/'.$storage;if(file_put_contents($path,'',LOCK_EX)===false)fail('Не удалось создать файл.',503);chmod($path,0600);
            try{run($db,"INSERT INTO classwork_files(student_id,teacher_id,uploader_id,name,relative_path,storage_name,size,revision,updated_at) VALUES(?,?,?,?,?,?,0,1,strftime('%Y-%m-%dT%H:%M:%SZ','now'))",[$studentId,$editorTeacherId,$user['id'],$name,$relative,$storage]);$id=(int)$db->lastInsertId();}catch(Throwable $error){@unlink($path);throw $error;}
            reply(['id'=>$id,'name'=>$name,'path'=>$relative,'size'=>0,'revision'=>1],201);
        }
        if($action==='editor_rename'){
            $id=idValue($data,'id');$name=textValue($data,'name',240,true);$name=str_replace('\\','/',$name);
            if($name!==basename($name)||$name==='.'||$name==='..'||preg_match('/[\x00-\x1F\x7F]/',$name))fail('Укажите только имя файла, без папки.');
            $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));if(!in_array($ext,$editable,true))fail('Это расширение файла не поддерживается редактором.');
            $record=run($db,'SELECT * FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$id,$studentId,$editorTeacherId])->fetch();if(!$record)fail('Файл не найден.',404);
            $parent=dirname($record['relative_path']);$relative=$parent==='.'?$name:$parent.'/'.$name;if(strlen($relative)>500)fail('Путь файла получился слишком длинным.');
            if(run($db,'SELECT id FROM classwork_files WHERE student_id=? AND teacher_id=? AND relative_path=? AND deleted=0 AND id<>?',[$studentId,$editorTeacherId,$relative,$id])->fetch())fail('Файл с таким именем уже существует.',409);
            run($db,"UPDATE classwork_files SET name=?,relative_path=?,uploader_id=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$name,$relative,$user['id'],$id]);
            reply(['ok'=>true,'id'=>$id,'name'=>$name,'path'=>$relative]);
        }
        if($action==='editor_delete'){
            $id=idValue($data,'id');$record=run($db,'SELECT id FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$id,$studentId,$editorTeacherId])->fetch();if(!$record)fail('Файл не найден.',404);
            $db->exec('BEGIN IMMEDIATE');try{run($db,'UPDATE classwork_files SET deleted=1 WHERE id=?',[$id]);run($db,'UPDATE editor_presence_context SET file_id=NULL,cursor_start=0,cursor_end=0 WHERE student_id=? AND teacher_id=? AND file_id=?',[$studentId,$editorTeacherId,$id]);run($db,"UPDATE editor_runs_context SET status='stopped',updated_at=? WHERE student_id=? AND teacher_id=? AND file_id=? AND status='running'",[time(),$studentId,$editorTeacherId,$id]);$db->exec('COMMIT');}catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
            reply(['ok'=>true]);
        }
        if($action==='editor_save'){
            $id=idValue($data,'id');$content=$data['content']??null;if(!is_string($content)||strlen($content)>5*1024*1024||!preg_match('//u',$content))fail('Код должен быть текстом не больше 5 МБ.');$expected=filter_var($data['revision']??null,FILTER_VALIDATE_INT);if($expected===false||$expected<1)fail('Некорректная версия файла.');
            $db->exec('BEGIN IMMEDIATE');try{$record=run($db,'SELECT * FROM classwork_files WHERE id=? AND student_id=? AND teacher_id=? AND deleted=0',[$id,$studentId,$editorTeacherId])->fetch();if(!$record){$db->exec('ROLLBACK');fail('Файл не найден.',404);}if((int)$record['revision']!==(int)$expected){$path=$directory.'/'.$record['storage_name'];$current=is_file($path)?file_get_contents($path):false;$db->exec('ROLLBACK');if($current===false)fail('Файл отсутствует на сервере.',404);reply(['error'=>'Файл уже изменён другим участником.','content'=>$current,'revision'=>(int)$record['revision'],'updated_at'=>$record['updated_at']],409);}
                $ext=strtolower(pathinfo($record['name'],PATHINFO_EXTENSION));if(!in_array($ext,$editable,true)){$db->exec('ROLLBACK');fail('Этот файл нельзя редактировать в браузере.',415);}if(!is_dir($directory)){$db->exec('ROLLBACK');fail('Папка файлов недоступна.',503);}$path=$directory.'/'.$record['storage_name'];$temp=tempnam($directory,'edit-');if($temp===false||file_put_contents($temp,$content,LOCK_EX)===false){if($temp)@unlink($temp);$db->exec('ROLLBACK');fail('Не удалось сохранить файл.',503);}chmod($temp,0600);if(!rename($temp,$path)){@unlink($temp);$db->exec('ROLLBACK');fail('Не удалось заменить файл.',503);}run($db,"UPDATE classwork_files SET uploader_id=?,size=?,revision=revision+1,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$user['id'],strlen($content),$id]);$revision=(int)$expected+1;$db->exec('COMMIT');
            }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
            reply(['ok'=>true,'revision'=>$revision,'size'=>strlen($content),'updated_at'=>gmdate('Y-m-d\TH:i:s\Z')]);
        }
        fail('Неизвестное действие.',404);
    }
    if (str_starts_with($action,'classwork_')) {
        $previewable=['','txt','csv','md','py','js','ts','jsx','tsx','html','css','json','xml','yaml','yml','sql','java','c','cpp','h','hpp','cs','go','rs','php','sh','ini','toml'];
        $allowed=array_merge($previewable,['xlsx','xls','ods']);
        $classworkTeacherId=activeTeacherId($db,$user);
        if($action==='classwork_state'){
            if($user['role']==='admin'){
                $students=run($db,"SELECT u.id,u.name,u.login,u.active FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL ORDER BY u.active DESC,u.name",[$user['id']])->fetchAll();
                $studentId=isset($_GET['student_id'])&&$_GET['student_id']!==''?idValue($_GET,'student_id'):(int)($students[0]['id']??0);
                if($studentId)requireOwnedStudent($db,$user,$studentId);
            }else{$students=[];$studentId=(int)$user['id'];}
            $files=$studentId?run($db,'SELECT id,student_id,name,relative_path,size,revision,updated_at,created_at FROM classwork_files WHERE student_id=? AND teacher_id=? AND deleted=0 ORDER BY relative_path',[$studentId,$classworkTeacherId])->fetchAll():[];
            reply(['user'=>publicUser($user),'students'=>$students,'student_id'=>$studentId,'files'=>$files]);
        }
        $fileRecord=null;
        if(in_array($action,['classwork_download','classwork_preview','classwork_remove'],true)){
            $source=in_array($action,['classwork_download','classwork_preview'],true)?$_GET:$data;
            $fileRecord=run($db,'SELECT * FROM classwork_files WHERE id=? AND teacher_id=? AND deleted=0',[idValue($source,'id'),$classworkTeacherId])->fetch();
            if(!$fileRecord||($user['role']==='admin'&&!run($db,"SELECT u.id FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.id=? AND u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL",[$fileRecord['student_id'],$user['id']])->fetch())||($user['role']!=='admin'&&(int)$fileRecord['student_id']!==(int)$user['id']))fail('Файл не найден.',404);
        }
        $directory=$private.'/classwork_uploads';
        if($action==='classwork_download'){
            $path=$directory.'/'.$fileRecord['storage_name'];if(!is_file($path))fail('Файл отсутствует на сервере.',404);
            header('Content-Type: application/octet-stream');header("Content-Disposition: attachment; filename=download; filename*=UTF-8''".rawurlencode($fileRecord['name']));header('Content-Length: '.filesize($path));header('Content-Security-Policy: sandbox');if(session_status()===PHP_SESSION_ACTIVE)session_write_close();readfile($path);exit;
        }
        if($action==='classwork_preview'){
            $ext=strtolower(pathinfo($fileRecord['name'],PATHINFO_EXTENSION));if(!in_array($ext,$previewable,true))fail('Этот формат можно скачать, но нельзя открыть в просмотрщике.',415);
            $path=$directory.'/'.$fileRecord['storage_name'];if(!is_file($path))fail('Файл отсутствует на сервере.',404);$size=filesize($path);if($size===false||$size>2*1024*1024)fail('Для просмотра файл должен быть не больше 2 МБ.',413);$content=file_get_contents($path);if($content===false||!preg_match('//u',$content))fail('Файл не является текстовым.',415);
            reply(['id'=>(int)$fileRecord['id'],'name'=>$fileRecord['name'],'path'=>$fileRecord['relative_path'],'extension'=>$ext,'size'=>$size,'content'=>$content]);
        }
        requireAdmin($user);
        if($action==='classwork_remove'){run($db,'UPDATE classwork_files SET deleted=1 WHERE id=?',[$fileRecord['id']]);reply(['ok'=>true]);}
        $studentId=idValue($data,'student_id');
        requireOwnedStudent($db,$user,$studentId,true);
        if($action==='classwork_sync'){
            $paths=$data['paths']??null;if(!is_array($paths)||count($paths)>200)fail('Некорректный список файлов.');$clean=[];
            foreach($paths as $relative){if(!is_string($relative)||strlen($relative)>500)fail('Некорректный путь файла.');$relative=str_replace('\\','/',$relative);if($relative===''||str_starts_with($relative,'/')||str_contains($relative,'//'))fail('Некорректный путь файла.');foreach(explode('/',$relative) as $segment)if($segment===''||$segment==='.'||$segment==='..')fail('Некорректный путь файла.');$clean[]=$relative;}
            if($clean){$marks=implode(',',array_fill(0,count($clean),'?'));run($db,"UPDATE classwork_files SET deleted=1 WHERE student_id=? AND teacher_id=? AND deleted=0 AND relative_path NOT IN ($marks)",array_merge([$studentId,$classworkTeacherId],$clean));}else run($db,'UPDATE classwork_files SET deleted=1 WHERE student_id=? AND teacher_id=? AND deleted=0',[$studentId,$classworkTeacherId]);
            reply(['ok'=>true,'count'=>count($clean)]);
        }
        if($action==='classwork_upload'){
            $file=$_FILES['file']??null;if(!$file||!is_array($file)||is_array($file['error']??null)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)fail('Файл не загружен. Проверьте размер файла.',413);
            $name=basename(str_replace('\\','/',(string)$file['name']));if($name===''||strlen($name)>240||preg_match('/[\x00-\x1F\x7F]/',$name)||!preg_match('//u',$name))fail('Некорректное имя файла.');$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));if(!in_array($ext,$allowed,true))fail('Этот тип файла не поддерживается.');
            $relative=textValue($data,'path',500,true);$relative=str_replace('\\','/',$relative);if(str_starts_with($relative,'/')||str_contains($relative,'//')||basename($relative)!==$name)fail('Некорректный путь файла.');foreach(explode('/',$relative) as $segment)if($segment===''||$segment==='.'||$segment==='..')fail('Некорректный путь файла.');
            $size=filesize($file['tmp_name']);if($size===false||$size>10*1024*1024)fail('Максимальный размер файла: 10 МБ.',413);if(!is_dir($directory)&&!mkdir($directory,0700,true))fail('Не удалось создать папку для файлов.',503);$storage=bin2hex(random_bytes(24)).'.bin';$path=$directory.'/'.$storage;
            $db->exec('BEGIN IMMEDIATE');try{run($db,'UPDATE classwork_files SET deleted=1 WHERE student_id=? AND teacher_id=? AND relative_path=? AND deleted=0',[$studentId,$classworkTeacherId,$relative]);if((int)run($db,'SELECT COUNT(*) FROM classwork_files WHERE student_id=? AND teacher_id=? AND deleted=0',[$studentId,$classworkTeacherId])->fetchColumn()>=200){$db->exec('ROLLBACK');fail('В папке ученика может быть не больше 200 файлов.');}if(!move_uploaded_file($file['tmp_name'],$path))throw new RuntimeException('Cannot move uploaded file');chmod($path,0600);run($db,'INSERT INTO classwork_files(student_id,teacher_id,uploader_id,name,relative_path,storage_name,size) VALUES(?,?,?,?,?,?,?)',[$studentId,$classworkTeacherId,$user['id'],$name,$relative,$storage,$size]);$id=(int)$db->lastInsertId();$db->exec('COMMIT');}catch(Throwable $error){$db->exec('ROLLBACK');if(is_file($path))unlink($path);throw $error;}
            reply(['id'=>$id,'name'=>$name,'path'=>$relative,'size'=>$size],201);
        }
        fail('Неизвестное действие.',404);
    }
    if ($action === 'bank_state') {
        if ($user['role'] === 'admin') {
            $items = run($db,"SELECT q.id,q.teacher_id,q.title,q.subject,q.topic,q.exam_number,q.difficulty,q.prompt,q.correct_answer,q.explanation,q.default_score,q.created_at,q.updated_at,u.name AS author_name,CASE WHEN q.teacher_id=? THEN 1 ELSE 0 END AS can_edit FROM question_bank q JOIN users u ON u.id=q.teacher_id WHERE q.deleted_at IS NULL AND u.active=1 AND u.deleted_at IS NULL ORDER BY q.updated_at DESC,q.id DESC",[$user['id']])->fetchAll();
        } else {
            $items = run($db,"SELECT q.id,q.teacher_id,q.title,q.subject,q.topic,q.exam_number,q.difficulty,q.prompt,q.correct_answer,q.explanation,q.default_score,q.created_at,q.updated_at,u.name AS author_name,0 AS can_edit FROM question_bank q JOIN users u ON u.id=q.teacher_id WHERE q.subject=? AND q.deleted_at IS NULL AND u.active=1 AND u.deleted_at IS NULL ORDER BY q.updated_at DESC,q.id DESC",[activeStudentSubject($db,$user)])->fetchAll();
        }
        $itemIds=array_map(static fn($item)=>(int)$item['id'],$items);$byItem=[];$partsByItem=[];
        if($itemIds){$marks=implode(',',array_fill(0,count($itemIds),'?'));$files=run($db,"SELECT id,bank_item_id,name,size,mime,created_at FROM question_bank_files WHERE deleted=0 AND bank_item_id IN ($marks) ORDER BY id",$itemIds)->fetchAll();foreach($files as $file)$byItem[$file['bank_item_id']][]=$file;}
        if($itemIds){$marks=implode(',',array_fill(0,count($itemIds),'?'));$parts=run($db,"SELECT bank_item_id,part_number,prompt,correct_answer,explanation,default_score FROM question_bank_parts WHERE bank_item_id IN ($marks) ORDER BY bank_item_id,part_number",$itemIds)->fetchAll();foreach($parts as $part)$partsByItem[$part['bank_item_id']][]=$part;}
        foreach($items as &$item){$item['files']=$byItem[$item['id']]??[];$item['parts']=$partsByItem[$item['id']]??[];}unset($item);
        reply(['user'=>publicUser($user),'items'=>$items,'subjects'=>['Информатика','Математика'],'csrf'=>$_SESSION['csrf']]);
    }
    if (in_array($action,['bank_file_upload','bank_file_delete','bank_file_download','bank_file_view'],true)) {
        $source=in_array($action,['bank_file_download','bank_file_view'],true)?$_GET:$data;
        if(in_array($action,['bank_file_download','bank_file_view'],true)){
            $fileId=idValue($source,'id');$record=run($db,'SELECT f.*,q.teacher_id,q.subject,q.deleted_at AS bank_deleted,u.active AS teacher_active,u.deleted_at AS teacher_deleted FROM question_bank_files f JOIN question_bank q ON q.id=f.bank_item_id JOIN users u ON u.id=q.teacher_id WHERE f.id=? AND f.deleted=0',[$fileId])->fetch();
            if(!$record)fail('Файл не найден.',404);
            if($user['role']==='admin'){$visible=$record['bank_deleted']===null&&(int)$record['teacher_active']&&$record['teacher_deleted']===null;}else{$visible=($record['subject']===activeStudentSubject($db,$user)&&$record['bank_deleted']===null&&(int)$record['teacher_active']&&$record['teacher_deleted']===null)||(bool)run($db,'SELECT 1 FROM homework_questions q JOIN homeworks h ON h.id=q.homework_id WHERE q.bank_item_id=? AND h.student_id=? AND h.deleted_at IS NULL LIMIT 1',[$record['bank_item_id'],$user['id']])->fetchColumn()||(bool)run($db,'SELECT 1 FROM editor_assignments_context WHERE bank_item_id=? AND student_id=? LIMIT 1',[$record['bank_item_id'],$user['id']])->fetchColumn();}
            if(!$visible)fail('Файл не найден.',404);
            $path=$private.'/bank_uploads/'.$record['storage_name'];if(!is_file($path))fail('Файл отсутствует на сервере.',404);
            if($action==='bank_file_view'){
                $imageTypes=['image/png','image/jpeg','image/gif','image/webp'];if(!in_array($record['mime'],$imageTypes,true))fail('Этот файл нельзя показать как изображение.',415);
                header('Content-Type: '.$record['mime']);header('Content-Disposition: inline');
            }else{header('Content-Type: application/octet-stream');header("Content-Disposition: attachment; filename=download; filename*=UTF-8''".rawurlencode($record['name']));}
            header('Content-Length: '.filesize($path));header('Content-Security-Policy: sandbox');if(session_status()===PHP_SESSION_ACTIVE)session_write_close();readfile($path);exit;
        }
        requireAdmin($user);$itemId=idValue($data,'bank_item_id');$item=run($db,'SELECT id FROM question_bank WHERE id=? AND teacher_id=? AND deleted_at IS NULL',[$itemId,$user['id']])->fetch();if(!$item)fail('Задание банка не найдено.',404);
        if($action==='bank_file_delete'){$fileId=idValue($data,'id');$changed=run($db,'UPDATE question_bank_files SET deleted=1 WHERE id=? AND bank_item_id=? AND deleted=0',[$fileId,$itemId]);if(!$changed->rowCount())fail('Файл не найден.',404);reply(['ok'=>true]);}
        $file=$_FILES['file']??null;if(!$file||!is_array($file)||is_array($file['error']??null)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)fail('Файл не загружен.',413);
        $name=basename(str_replace('\\','/',(string)$file['name']));if($name===''||strlen($name)>240||preg_match('/[\x00-\x1F\x7F]/',$name)||!preg_match('//u',$name))fail('Некорректное имя файла.');
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$types=['png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','txt'=>'text/plain','md'=>'text/markdown','py'=>'text/x-python','csv'=>'text/csv','doc'=>'application/msword','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','odt'=>'application/vnd.oasis.opendocument.text','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','xls'=>'application/vnd.ms-excel','ods'=>'application/vnd.oasis.opendocument.spreadsheet'];if(!isset($types[$ext]))fail('Можно загрузить изображение, TXT, MD, CSV, Python, Word, ODT, Excel или ODS.');
        $size=filesize($file['tmp_name']);if($size===false||$size>10*1024*1024)fail('Максимальный размер файла: 10 МБ.',413);if((int)run($db,'SELECT COUNT(*) FROM question_bank_files WHERE bank_item_id=? AND deleted=0',[$itemId])->fetchColumn()>=8)fail('К заданию можно прикрепить не больше 8 файлов.');
        $directory=$private.'/bank_uploads';if(!is_dir($directory)&&!mkdir($directory,0700,true))fail('Не удалось создать папку для файлов.',503);$storage=bin2hex(random_bytes(24)).'.bin';$path=$directory.'/'.$storage;if(!move_uploaded_file($file['tmp_name'],$path))fail('Не удалось сохранить файл.',500);chmod($path,0600);run($db,'INSERT INTO question_bank_files(bank_item_id,uploader_id,name,storage_name,size,mime) VALUES(?,?,?,?,?,?)',[$itemId,$user['id'],$name,$storage,$size,$types[$ext]]);reply(['id'=>(int)$db->lastInsertId(),'name'=>$name,'size'=>$size,'mime'=>$types[$ext]],201);
    }
    if ($action === 'bank_save') {
        requireAdmin($user);
        $title=textValue($data,'title',250,true);$subject=bankSubject($data);$topic=textValue($data,'topic',100);
        $examNumber=filter_var($data['exam_number']??null,FILTER_VALIDATE_INT);if($examNumber===false||$examNumber<1||$examNumber>27)fail('Выберите номер задания от 1 до 27.');if($subject==='Информатика'&&in_array($examNumber,[20,21],true))$examNumber=19;
        $difficulty=textValue($data,'difficulty',20,true);if(!in_array($difficulty,['easy','medium','hard'],true))fail('Некорректная сложность.');
        $parts=[];$composite=$subject==='Информатика'&&$examNumber===19;
        if($composite){
            $rawParts=$data['parts']??null;if(!is_array($rawParts)||count($rawParts)!==3)fail('Заполните задания 19, 20 и 21.');$seen=[];
            foreach($rawParts as $raw){if(!is_array($raw))fail('Некорректная часть задания.');$number=filter_var($raw['part_number']??null,FILTER_VALIDATE_INT);if(!in_array($number,[19,20,21],true)||isset($seen[$number]))fail('Заполните задания 19, 20 и 21.');$seen[$number]=true;$partScore=filter_var($raw['default_score']??null,FILTER_VALIDATE_INT);if($partScore===false||$partScore<1||$partScore>1000)fail('Балл каждой части должен быть от 1 до 1000.');$parts[]=['part_number'=>$number,'prompt'=>textValue($raw,'prompt',30000,true),'correct_answer'=>textValue($raw,'correct_answer',5000,true),'explanation'=>textValue($raw,'explanation',15000),'default_score'=>(int)$partScore];}
            usort($parts,static fn($a,$b)=>$a['part_number']<=>$b['part_number']);$prompt=implode("\n\n",array_map(static fn($part)=>$part['part_number'].'. '.$part['prompt'],$parts));$answer=implode("\n",array_map(static fn($part)=>$part['part_number'].': '.$part['correct_answer'],$parts));$explanation='';$score=array_sum(array_column($parts,'default_score'));
        }else{$prompt=textValue($data,'prompt',30000,true);$answer=textValue($data,'correct_answer',5000,true);$explanation=textValue($data,'explanation',15000);$score=filter_var($data['default_score']??null,FILTER_VALIDATE_INT);if($score===false||$score<1||$score>1000)fail('Балл должен быть от 1 до 1000.');}
        $db->exec('BEGIN IMMEDIATE');try{
            if(!empty($data['id'])){$id=idValue($data,'id');$changed=run($db,"UPDATE question_bank SET title=?,subject=?,topic=?,exam_number=?,difficulty=?,prompt=?,correct_answer=?,explanation=?,default_score=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=? AND teacher_id=? AND deleted_at IS NULL",[$title,$subject,$topic,$examNumber,$difficulty,$prompt,$answer,$explanation,$score,$id,$user['id']]);if(!$changed->rowCount())fail('Задание банка не найдено.',404);}else{run($db,'INSERT INTO question_bank(teacher_id,title,subject,topic,exam_number,difficulty,prompt,correct_answer,explanation,default_score) VALUES(?,?,?,?,?,?,?,?,?,?)',[$user['id'],$title,$subject,$topic,$examNumber,$difficulty,$prompt,$answer,$explanation,$score]);$id=(int)$db->lastInsertId();}
            run($db,'DELETE FROM question_bank_parts WHERE bank_item_id=?',[$id]);foreach($parts as $part)run($db,'INSERT INTO question_bank_parts(bank_item_id,part_number,prompt,correct_answer,explanation,default_score) VALUES(?,?,?,?,?,?)',[$id,$part['part_number'],$part['prompt'],$part['correct_answer'],$part['explanation'],$part['default_score']]);$db->exec('COMMIT');
        }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        reply(['id'=>$id]);
    }
    if ($action === 'bank_delete') {
        requireAdmin($user);$id=idValue($data,'id');
        $changed=run($db,"UPDATE question_bank SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=? AND teacher_id=? AND deleted_at IS NULL",[$id,$user['id']]);
        if(!$changed->rowCount())fail('Задание банка не найдено.',404);reply(['ok'=>true]);
    }
    if ($action === 'homework_create') {
        requireAdmin($user);
        $title=textValue($data,'title',250,true);$subject=textValue($data,'subject',100,true);$description=textValue($data,'description',10000);$due=validDate(textValue($data,'due_date',10));
        $rawStudents=$data['student_ids']??null;if(!is_array($rawStudents)||!$rawStudents||count($rawStudents)>200)fail('Выберите от 1 до 200 учеников.');
        $studentIds=[];foreach($rawStudents as $raw){$id=filter_var($raw,FILTER_VALIDATE_INT);if($id===false||$id<1)fail('Некорректный ученик.');$studentIds[]=(int)$id;}$studentIds=array_values(array_unique($studentIds));
        $marks=implode(',',array_fill(0,count($studentIds),'?'));$found=run($db,"SELECT u.id FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.id IN ($marks) AND u.role='student' AND st.teacher_id=? AND u.active=1 AND u.deleted_at IS NULL",array_merge($studentIds,[$user['id']]))->fetchAll();if(count($found)!==count($studentIds))fail('Один из учеников не найден или его доступ приостановлен.',404);
        $rawQuestions=$data['questions']??null;if(!is_array($rawQuestions)||!$rawQuestions||count($rawQuestions)>90)fail('В домашней работе должно быть от 1 до 90 частей заданий.');
        $questions=[];$total=0;$seenBankItems=[];$position=0;
        foreach($rawQuestions as $raw){
            if(!is_array($raw))fail('Некорректное задание.');
            $bankId=isset($raw['bank_item_id'])&&$raw['bank_item_id']!==''?filter_var($raw['bank_item_id'],FILTER_VALIDATE_INT):null;
            if($bankId){if(isset($seenBankItems[(int)$bankId]))fail('Одно задание банка нельзя добавить в домашнюю работу дважды.');$seenBankItems[(int)$bankId]=true;$item=run($db,"SELECT q.* FROM question_bank q JOIN users u ON u.id=q.teacher_id WHERE q.id=? AND q.deleted_at IS NULL AND u.active=1 AND u.deleted_at IS NULL",[(int)$bankId])->fetch();if(!$item)fail('Одно из заданий банка больше недоступно.',404);$parts=run($db,'SELECT part_number,prompt,correct_answer,explanation,default_score FROM question_bank_parts WHERE bank_item_id=? ORDER BY part_number',[(int)$bankId])->fetchAll();if($parts){foreach($parts as $part){$q=['bank_item_id'=>(int)$item['id'],'part_number'=>(int)$part['part_number'],'title'=>$item['title'],'prompt'=>$part['prompt'],'correct_answer'=>$part['correct_answer'],'explanation'=>$part['explanation'],'max_score'=>(int)$part['default_score'],'position'=>++$position];$total+=(int)$q['max_score'];$questions[]=$q;}}else{$q=['bank_item_id'=>(int)$item['id'],'part_number'=>null,'title'=>$item['title'],'prompt'=>$item['prompt'],'correct_answer'=>$item['correct_answer'],'explanation'=>$item['explanation'],'max_score'=>(int)$item['default_score'],'position'=>++$position];$total+=(int)$q['max_score'];$questions[]=$q;}}
            else{$q=['bank_item_id'=>null,'part_number'=>null,'title'=>textValue($raw,'title',250,true),'prompt'=>textValue($raw,'prompt',30000,true),'correct_answer'=>textValue($raw,'correct_answer',5000,true),'explanation'=>textValue($raw,'explanation',15000),'position'=>++$position];$q['max_score']=filter_var($raw['max_score']??null,FILTER_VALIDATE_INT);if($q['max_score']===false||$q['max_score']<1||$q['max_score']>1000)fail('Проверьте баллы у заданий.');$total+=(int)$q['max_score'];$questions[]=$q;}
        }
        if(count($questions)>90)fail('После разделения составных заданий получилось больше 90 частей.');if($total>10000)fail('Суммарный балл слишком большой.');
        $groupId=count($studentIds)>1?bin2hex(random_bytes(12)):null;$ids=[];$db->exec('BEGIN IMMEDIATE');
        try{foreach($studentIds as $studentId){run($db,'INSERT INTO homeworks(student_id,created_by,group_id,title,subject,description,due_date,max_score) VALUES(?,?,?,?,?,?,?,?)',[$studentId,$user['id'],$groupId,$title,$subject,$description,$due,$total]);$homeworkId=(int)$db->lastInsertId();$ids[]=$homeworkId;foreach($questions as $q)run($db,'INSERT INTO homework_questions(homework_id,bank_item_id,part_number,position,title,prompt,correct_answer,explanation,max_score) VALUES(?,?,?,?,?,?,?,?,?)',[$homeworkId,$q['bank_item_id'],$q['part_number'],$q['position'],$q['title'],$q['prompt'],$q['correct_answer'],$q['explanation'],$q['max_score']]);}$db->exec('COMMIT');}catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}
        foreach($studentIds as $index=>$studentId)pushNotifyUser($db,$private,$studentId,'Новое домашнее задание',$title,'/homework.html?id='.$ids[$index],'homework-'.$ids[$index]);
        reply(['id'=>$ids[0],'ids'=>$ids,'count'=>count($ids),'group_id'=>$groupId],201);
    }
    if ($action === 'homework_detail') {
        $id=idValue($_GET,'id');
        $homework=$user['role']==='admin'?run($db,'SELECT h.*,u.name AS student_name FROM homeworks h JOIN users u ON u.id=h.student_id WHERE h.id=? AND h.created_by=? AND h.deleted_at IS NULL',[$id,$user['id']])->fetch():run($db,'SELECT h.*,u.name AS student_name FROM homeworks h JOIN users u ON u.id=h.student_id WHERE h.id=? AND h.student_id=? AND h.created_by=? AND h.deleted_at IS NULL',[$id,$user['id'],activeTeacherId($db,$user)])->fetch();
        if(!$homework)fail('Домашняя работа не найдена.',404);
        $questions=run($db,'SELECT * FROM homework_questions WHERE homework_id=? ORDER BY position',[$id])->fetchAll();
        $files=run($db,'SELECT f.id,f.question_id,f.name,f.size,f.created_at FROM homework_files f JOIN homework_questions q ON q.id=f.question_id WHERE q.homework_id=? AND f.deleted=0 ORDER BY f.id',[$id])->fetchAll();$byQuestion=[];foreach($files as $file)$byQuestion[$file['question_id']][]=$file;
        $bankIds=array_values(array_unique(array_filter(array_map(static fn($question)=>isset($question['bank_item_id'])?(int)$question['bank_item_id']:0,$questions))));$materialsByBank=[];
        if($bankIds){$marks=implode(',',array_fill(0,count($bankIds),'?'));$materials=run($db,"SELECT id,bank_item_id,name,size,mime FROM question_bank_files WHERE deleted=0 AND bank_item_id IN ($marks) ORDER BY id",$bankIds)->fetchAll();foreach($materials as $material)$materialsByBank[$material['bank_item_id']][]=$material;}
        foreach($questions as &$question){$question['files']=$byQuestion[$question['id']]??[];$question['materials']=$materialsByBank[$question['bank_item_id']]??[];if($user['role']!=='admin'&&$homework['status']==='assigned'){unset($question['correct_answer'],$question['explanation']);}}unset($question);
        $students=[];$assignmentStudentIds=[];
        if($user['role']==='admin'){
            $students=run($db,"SELECT u.id,u.name,u.active FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL ORDER BY u.name COLLATE NOCASE",[$user['id']])->fetchAll();
            $assignmentRows=!empty($homework['group_id'])?run($db,'SELECT student_id FROM homeworks WHERE group_id=? AND created_by=? AND deleted_at IS NULL ORDER BY id',[$homework['group_id'],$user['id']])->fetchAll():[['student_id'=>$homework['student_id']]];
            $assignmentStudentIds=array_map(static fn($row)=>(int)$row['student_id'],$assignmentRows);
        }
        reply(['user'=>publicUser($user),'homework'=>$homework,'questions'=>$questions,'students'=>$students,'assignment_student_ids'=>$assignmentStudentIds,'csrf'=>$_SESSION['csrf']]);
    }
    if ($action === 'homework_edit') {
        requireAdmin($user);$id=idValue($data,'id');
        $source=run($db,'SELECT * FROM homeworks WHERE id=? AND created_by=? AND deleted_at IS NULL',[$id,$user['id']])->fetch();if(!$source)fail('Домашняя работа не найдена.',404);
        $title=textValue($data,'title',250,true);$subject=textValue($data,'subject',100,true);$description=textValue($data,'description',10000);$due=validDate(textValue($data,'due_date',10));
        $rawQuestions=$data['questions']??null;if(!is_array($rawQuestions)||!$rawQuestions||count($rawQuestions)>90)fail('В домашней работе должно быть от 1 до 90 частей заданий.');
        $existing=run($db,'SELECT id,position FROM homework_questions WHERE homework_id=? ORDER BY position',[$id])->fetchAll();if(count($existing)!==count($rawQuestions))fail('Состав работы изменился. Обновите страницу.');
        $positionById=[];foreach($existing as $item)$positionById[(int)$item['id']]=(int)$item['position'];$questions=[];$seen=[];$total=0;
        foreach($rawQuestions as $raw){if(!is_array($raw))fail('Некорректное задание.');$questionId=filter_var($raw['id']??null,FILTER_VALIDATE_INT);if($questionId===false||!isset($positionById[(int)$questionId])||isset($seen[(int)$questionId]))fail('Состав работы изменился. Обновите страницу.');$seen[(int)$questionId]=true;
            $score=filter_var($raw['max_score']??null,FILTER_VALIDATE_INT);if($score===false||$score<1||$score>1000)fail('Проверьте баллы у заданий.');$questions[]=['position'=>$positionById[(int)$questionId],'title'=>textValue($raw,'title',250,true),'prompt'=>textValue($raw,'prompt',30000,true),'correct_answer'=>textValue($raw,'correct_answer',5000,true),'explanation'=>textValue($raw,'explanation',15000),'max_score'=>(int)$score];$total+=(int)$score;
        }
        if(count($seen)!==count($existing)||$total>10000)fail('Проверьте состав и баллы домашней работы.');
        $targets=!empty($source['group_id'])?run($db,'SELECT id FROM homeworks WHERE group_id=? AND created_by=? AND deleted_at IS NULL',[$source['group_id'],$user['id']])->fetchAll():[['id'=>$id]];
        $db->exec('BEGIN IMMEDIATE');try{foreach($targets as $target){$targetId=(int)$target['id'];run($db,"UPDATE homeworks SET title=?,subject=?,description=?,due_date=?,max_score=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$title,$subject,$description,$due,$total,$targetId]);foreach($questions as $question){run($db,'UPDATE homework_questions SET title=?,prompt=?,correct_answer=?,explanation=?,max_score=?,auto_correct=NULL,awarded_score=CASE WHEN awarded_score>? THEN ? ELSE awarded_score END WHERE homework_id=? AND position=?',[$question['title'],$question['prompt'],$question['correct_answer'],$question['explanation'],$question['max_score'],$question['max_score'],$question['max_score'],$targetId,$question['position']]);}run($db,"UPDATE homeworks SET score=(SELECT COALESCE(SUM(awarded_score),0) FROM homework_questions WHERE homework_id=?) WHERE id=? AND status='done'",[$targetId,$targetId]);}$db->exec('COMMIT');}catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        reply(['ok'=>true,'count'=>count($targets)]);
    }
    if ($action === 'homework_recipients_update') {
        requireAdmin($user);$id=idValue($data,'id');
        $source=run($db,'SELECT * FROM homeworks WHERE id=? AND created_by=? AND deleted_at IS NULL',[$id,$user['id']])->fetch();if(!$source)fail('Домашняя работа не найдена.',404);
        $rawStudents=$data['student_ids']??null;if(!is_array($rawStudents)||!$rawStudents||count($rawStudents)>200)fail('Выберите от 1 до 200 учеников.');
        $studentIds=[];foreach($rawStudents as $raw){$studentId=filter_var($raw,FILTER_VALIDATE_INT);if($studentId===false||$studentId<1)fail('Некорректный ученик.');$studentIds[]=(int)$studentId;}$studentIds=array_values(array_unique($studentIds));
        $current=!empty($source['group_id'])?run($db,'SELECT h.*,u.name AS student_name FROM homeworks h JOIN users u ON u.id=h.student_id WHERE h.group_id=? AND h.created_by=? AND h.deleted_at IS NULL ORDER BY h.id',[$source['group_id'],$user['id']])->fetchAll():[array_merge($source,['student_name'=>(string)run($db,'SELECT name FROM users WHERE id=?',[$source['student_id']])->fetchColumn()])];
        $currentByStudent=[];foreach($current as $item)$currentByStudent[(int)$item['student_id']]=$item;
        $marks=implode(',',array_fill(0,count($studentIds),'?'));$found=run($db,"SELECT u.id,u.active FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.id IN ($marks) AND u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL",array_merge($studentIds,[$user['id']]))->fetchAll();if(count($found)!==count($studentIds))fail('Один из учеников не найден.',404);
        foreach($found as $student){$studentId=(int)$student['id'];if(!(int)$student['active']&&!isset($currentByStudent[$studentId]))fail('Нельзя назначить работу ученику с приостановленным доступом.',409);}
        $selected=array_fill_keys($studentIds,true);$blocked=[];
        foreach($current as $item){$studentId=(int)$item['student_id'];if(isset($selected[$studentId]))continue;$progress=(int)run($db,"SELECT COUNT(*) FROM homework_questions q WHERE q.homework_id=? AND (trim(q.answer_text)<>'' OR trim(q.code_text)<>'' OR EXISTS(SELECT 1 FROM homework_files f WHERE f.question_id=q.id AND f.deleted=0))",[$item['id']])->fetchColumn();if($item['status']!=='assigned'||$progress>0)$blocked[]=$item['student_name'];}
        if($blocked)fail('Нельзя снять работу: '.implode(', ',$blocked).' уже начал(а) выполнение. Ответы и файлы сохранены.',409);
        $templateQuestions=run($db,'SELECT bank_item_id,part_number,position,title,prompt,correct_answer,explanation,max_score FROM homework_questions WHERE homework_id=? ORDER BY position',[$id])->fetchAll();if(!$templateQuestions)fail('В домашней работе нет заданий.',409);
        $groupId=count($studentIds)>1?($source['group_id']?:bin2hex(random_bytes(12))):null;$ids=[];$added=0;$removed=0;$addedAssignments=[];
        $db->exec('BEGIN IMMEDIATE');try{
            foreach($current as $item){$studentId=(int)$item['student_id'];if(isset($selected[$studentId])){run($db,"UPDATE homeworks SET group_id=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$groupId,$item['id']]);}else{run($db,"UPDATE homeworks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$item['id']]);$removed++;}}
            foreach($studentIds as $studentId){if(isset($currentByStudent[$studentId])){$ids[]=(int)$currentByStudent[$studentId]['id'];continue;}run($db,'INSERT INTO homeworks(student_id,created_by,group_id,title,subject,description,due_date,max_score) VALUES(?,?,?,?,?,?,?,?)',[$studentId,$user['id'],$groupId,$source['title'],$source['subject'],$source['description'],$source['due_date'],$source['max_score']]);$newId=(int)$db->lastInsertId();$ids[]=$newId;$added++;$addedAssignments[]=[$studentId,$newId];foreach($templateQuestions as $question)run($db,'INSERT INTO homework_questions(homework_id,bank_item_id,part_number,position,title,prompt,correct_answer,explanation,max_score) VALUES(?,?,?,?,?,?,?,?,?)',[$newId,$question['bank_item_id'],$question['part_number'],$question['position'],$question['title'],$question['prompt'],$question['correct_answer'],$question['explanation'],$question['max_score']]);}
            $db->exec('COMMIT');
        }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        foreach($addedAssignments as [$studentId,$newId])pushNotifyUser($db,$private,$studentId,'Новое домашнее задание',$source['title'],'/homework.html?id='.$newId,'homework-'.$newId);
        reply(['ok'=>true,'id'=>$ids[0],'ids'=>$ids,'count'=>count($ids),'group_id'=>$groupId,'added'=>$added,'removed'=>$removed]);
    }
    if ($action === 'homework_save_progress') {
        if($user['role']!=='student')fail('Ответы сохраняет ученик.',403);$id=idValue($data,'id');
        $homework=run($db,"SELECT * FROM homeworks WHERE id=? AND student_id=? AND created_by=? AND deleted_at IS NULL",[$id,$user['id'],activeTeacherId($db,$user)])->fetch();if(!$homework)fail('Домашняя работа не найдена.',404);if(!in_array($homework['status'],['assigned','revision'],true))fail('Работа уже отправлена.',409);
        $answers=$data['answers']??null;if(!is_array($answers)||count($answers)>90)fail('Некорректные ответы.');$db->exec('BEGIN IMMEDIATE');
        try{foreach($answers as $answer){if(!is_array($answer))fail('Некорректный ответ.');$questionId=filter_var($answer['id']??null,FILTER_VALIDATE_INT);if($questionId===false)fail('Некорректное задание.');$text=textValue($answer,'answer_text',10000);$code=textValue($answer,'code_text',30000);$changed=run($db,'UPDATE homework_questions SET answer_text=?,code_text=?,auto_correct=NULL WHERE id=? AND homework_id=?',[$text,$code,$questionId,$id]);if(!$changed->rowCount())fail('Задание не найдено.',404);}run($db,"UPDATE homeworks SET updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$id]);$db->exec('COMMIT');}catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}reply(['ok'=>true]);
    }
    if ($action === 'homework_submit') {
        if($user['role']!=='student')fail('Работу отправляет ученик.',403);$id=idValue($data,'id');$homework=run($db,'SELECT * FROM homeworks WHERE id=? AND student_id=? AND created_by=? AND deleted_at IS NULL',[$id,$user['id'],activeTeacherId($db,$user)])->fetch();if(!$homework)fail('Домашняя работа не найдена.',404);if(!in_array($homework['status'],['assigned','revision'],true))fail('Работа уже отправлена.',409);
        $questions=run($db,'SELECT * FROM homework_questions WHERE homework_id=?',[$id])->fetchAll();$responded=0;$db->exec('BEGIN IMMEDIATE');try{foreach($questions as $q){$hasFile=(int)run($db,'SELECT COUNT(*) FROM homework_files WHERE question_id=? AND deleted=0',[$q['id']])->fetchColumn()>0;if(trim($q['answer_text'])!==''||trim($q['code_text'])!==''||$hasFile)$responded++;$auto=trim($q['answer_text'])===''?null:(normalizedAnswer($q['answer_text'])===normalizedAnswer($q['correct_answer'])?1:0);run($db,"UPDATE homework_questions SET auto_correct=?,awarded_score=NULL,teacher_feedback='' WHERE id=?",[$auto,$q['id']]);}if(!$responded){$db->exec('ROLLBACK');fail('Добавьте хотя бы один ответ, код или файл.');}run($db,"UPDATE homeworks SET status='submitted',submitted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),completed_at=NULL,score=NULL,feedback='',updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$id]);$db->exec('COMMIT');}catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        pushNotifyUser($db,$private,(int)$homework['created_by'],'Ученик добавил решение',$user['name'].' отправил(а) работу «'.$homework['title'].'».','/homework.html?id='.$id,'homework-submitted-'.$id);
        reply(['ok'=>true,'answered'=>$responded,'total'=>count($questions)]);
    }
    if ($action === 'homework_review') {
        requireAdmin($user);$id=idValue($data,'id');$homework=run($db,'SELECT * FROM homeworks WHERE id=? AND created_by=? AND deleted_at IS NULL',[$id,$user['id']])->fetch();if(!$homework)fail('Домашняя работа не найдена.',404);if(!in_array($homework['status'],['submitted','revision','done'],true))fail('Ученик ещё не отправил эту работу.',409);$status=textValue($data,'status',20,true);if(!in_array($status,['done','revision'],true))fail('Некорректный результат проверки.');$feedback=textValue($data,'feedback',20000);if($status==='revision'&&$feedback==='')fail('Напишите, что нужно исправить.');$reviews=$data['questions']??[];$questionCount=(int)run($db,'SELECT COUNT(*) FROM homework_questions WHERE homework_id=?',[$id])->fetchColumn();if(!is_array($reviews)||count($reviews)!==$questionCount||count($reviews)>90)fail('Отметьте результат каждой части задания.');
        $seen=[];$db->exec('BEGIN IMMEDIATE');try{foreach($reviews as $review){if(!is_array($review))fail('Некорректный результат.');$questionId=filter_var($review['id']??null,FILTER_VALIDATE_INT);if($questionId===false||isset($seen[(int)$questionId]))fail('Некорректный список заданий.');$seen[(int)$questionId]=true;$question=run($db,'SELECT max_score FROM homework_questions WHERE id=? AND homework_id=?',[$questionId,$id])->fetch();if(!$question)fail('Задание не найдено.',404);$correct=filter_var($review['correct']??null,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);if($correct===null)fail('Отметьте каждое задание как правильное или неправильное.');$score=$correct?(int)$question['max_score']:0;run($db,"UPDATE homework_questions SET awarded_score=?,teacher_feedback='' WHERE id=?",[$score,$questionId]);}$total=(int)run($db,'SELECT COALESCE(SUM(awarded_score),0) FROM homework_questions WHERE homework_id=?',[$id])->fetchColumn();run($db,"UPDATE homeworks SET status=?,feedback=?,score=?,completed_at=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$status,$feedback,$total,$status==='done'?gmdate('Y-m-d\\TH:i:s\\Z'):null,$id]);$db->exec('COMMIT');}catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}reply(['ok'=>true,'score'=>$total,'max_score'=>(int)$homework['max_score']]);
    }
    if ($action === 'homework_delete') {
        requireAdmin($user);$id=idValue($data,'id');$homework=run($db,'SELECT group_id FROM homeworks WHERE id=? AND created_by=? AND deleted_at IS NULL',[$id,$user['id']])->fetch();if(!$homework)fail('Домашняя работа не найдена.',404);$group=($data['scope']??'')==='group'&&!empty($homework['group_id']);$changed=$group?run($db,"UPDATE homeworks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE group_id=? AND created_by=? AND deleted_at IS NULL",[$homework['group_id'],$user['id']]):run($db,"UPDATE homeworks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=? AND created_by=? AND deleted_at IS NULL",[$id,$user['id']]);reply(['ok'=>true,'count'=>$changed->rowCount()]);
    }
    if (in_array($action,['homework_file_upload','homework_file_remove','homework_file_download'],true)) {
        $source=$action==='homework_file_download'?$_GET:$data;$questionId=idValue($source,'question_id');$question=run($db,'SELECT q.*,h.student_id,h.created_by,h.status,h.deleted_at FROM homework_questions q JOIN homeworks h ON h.id=q.homework_id WHERE q.id=?',[$questionId])->fetch();if(!$question||$question['deleted_at']!==null||($user['role']==='admin'&&(int)$question['created_by']!==(int)$user['id'])||($user['role']!=='admin'&&(int)$question['student_id']!==(int)$user['id']))fail('Файл не найден.',404);$directory=$private.'/homework_uploads';
        if($action==='homework_file_download'){$fileId=idValue($_GET,'id');$file=run($db,'SELECT * FROM homework_files WHERE id=? AND question_id=? AND deleted=0',[$fileId,$questionId])->fetch();if(!$file)fail('Файл не найден.',404);$path=$directory.'/'.$file['storage_name'];if(!is_file($path))fail('Файл отсутствует на сервере.',404);header('Content-Type: application/octet-stream');header("Content-Disposition: attachment; filename=download; filename*=UTF-8''".rawurlencode($file['name']));header('Content-Length: '.filesize($path));header('Content-Security-Policy: sandbox');if(session_status()===PHP_SESSION_ACTIVE)session_write_close();readfile($path);exit;}
        if($user['role']!=='student'||!in_array($question['status'],['assigned','revision'],true))fail('Файлы можно менять до отправки работы.',403);
        if($action==='homework_file_remove'){$fileId=idValue($data,'id');$changed=run($db,'UPDATE homework_files SET deleted=1 WHERE id=? AND question_id=? AND deleted=0',[$fileId,$questionId]);if(!$changed->rowCount())fail('Файл не найден.',404);reply(['ok'=>true]);}
        $file=$_FILES['file']??null;if(!$file||!is_array($file)||is_array($file['error']??null)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)fail('Файл не загружен.',413);$name=basename(str_replace('\\','/',(string)$file['name']));if($name===''||strlen($name)>240||preg_match('/[\x00-\x1F\x7F]/',$name)||!preg_match('//u',$name))fail('Некорректное имя файла.');$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$allowed=['xlsx','xls','ods','csv','txt','md','py','js','ts','jsx','tsx','html','css','json','xml','yaml','yml','sql','java','c','cpp','h','hpp','cs','go','rs','php','sh','ini','toml'];if(!in_array($ext,$allowed,true))fail('Этот тип файла не поддерживается.');$size=filesize($file['tmp_name']);if($size===false||$size>10*1024*1024)fail('Максимальный размер файла: 10 МБ.',413);if((int)run($db,'SELECT COUNT(*) FROM homework_files WHERE question_id=? AND deleted=0',[$questionId])->fetchColumn()>=5)fail('К одному заданию можно прикрепить не больше 5 файлов.');if(!is_dir($directory)&&!mkdir($directory,0700,true))fail('Не удалось создать папку для файлов.',503);$storage=bin2hex(random_bytes(24)).'.bin';$path=$directory.'/'.$storage;if(!move_uploaded_file($file['tmp_name'],$path))fail('Не удалось сохранить файл.',500);chmod($path,0600);run($db,'INSERT INTO homework_files(question_id,uploader_id,name,storage_name,size) VALUES(?,?,?,?,?)',[$questionId,$user['id'],$name,$storage,$size]);reply(['id'=>(int)$db->lastInsertId(),'name'=>$name,'size'=>$size],201);
    }
    if ($action === 'logout') {
        clearRemember($db,$rememberCookie,$secure);
        $_SESSION=[]; session_destroy(); setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']); reply(['ok'=>true]);
    }
    if ($action === 'student_context') {
        if($user['role']!=='student')fail('Переключение предмета доступно ученику.',403);
        $teacherId=idValue($data,'teacher_id');
        $context=run($db,'SELECT 1 FROM student_teachers st JOIN users u ON u.id=st.teacher_id WHERE st.student_id=? AND st.teacher_id=? AND u.active=1 AND u.deleted_at IS NULL',[$user['id'],$teacherId])->fetchColumn();
        if(!$context)fail('Этот предмет недоступен.',404);
        $_SESSION['teacher_context_id']=$teacherId;
        reply(['ok'=>true]);
    }
    if($action==='owner_dashboard'){
        requireOwner($db,$user);
        $ownerId=ownerUserId($db);
        $teacherRows=$db->query("SELECT u.id,u.name,u.login,u.active,u.created_at,CASE WHEN u.id=$ownerId THEN 'owner' ELSE COALESCE(ta.access_type,'early_access') END AS access_type,ta.subscription_until,COALESCE(ta.note,'') AS note,ta.last_seen_at,(SELECT COUNT(DISTINCT st.student_id) FROM student_teachers st JOIN users su ON su.id=st.student_id WHERE st.teacher_id=u.id AND su.deleted_at IS NULL) AS student_count,(SELECT COUNT(*) FROM tasks t WHERE t.teacher_id=u.id AND t.deleted_at IS NULL) AS task_count,(SELECT COUNT(*) FROM homeworks h WHERE h.created_by=u.id AND h.deleted_at IS NULL) AS homework_count,(SELECT COUNT(*) FROM whiteboards w WHERE w.teacher_id=u.id AND w.deleted_at IS NULL) AS board_count FROM users u LEFT JOIN teacher_accounts ta ON ta.teacher_id=u.id WHERE u.role='admin' AND u.deleted_at IS NULL ORDER BY CASE WHEN u.id=$ownerId THEN 0 ELSE 1 END,u.name COLLATE NOCASE,u.id")->fetchAll();
        $summary=['teachers'=>count($teacherRows),'active_7d'=>0,'students'=>0,'new_30d'=>0,'early_access'=>0,'subscribers'=>0];
        $sevenDays=gmdate('Y-m-d\TH:i:s\Z',time()-7*86400);$thirtyDays=gmdate('Y-m-d\TH:i:s\Z',time()-30*86400);$today=gmdate('Y-m-d');
        foreach($teacherRows as &$teacher){
            $teacher['is_owner']=(int)$teacher['id']===$ownerId;
            $subscription=$teacher['access_type']==='subscription'&&($teacher['subscription_until']===null||$teacher['subscription_until']===''||$teacher['subscription_until']>=$today);
            $teacher['subscription_active']=$subscription;
            if(!$teacher['is_owner']&&!$subscription)$summary['early_access']++;
            if($subscription)$summary['subscribers']++;
            if($teacher['last_seen_at']!==null&&$teacher['last_seen_at']>=$sevenDays)$summary['active_7d']++;
            if($teacher['created_at']>=$thirtyDays)$summary['new_30d']++;
            $summary['students']+=(int)$teacher['student_count'];
        }unset($teacher);
        reply(['summary'=>$summary,'teachers'=>$teacherRows]);
    }
    if($action==='owner_teacher_save'){
        requireOwner($db,$user);$teacherId=idValue($data,'id');$ownerId=ownerUserId($db);
        if(!run($db,"SELECT 1 FROM users WHERE id=? AND role='admin' AND deleted_at IS NULL",[$teacherId])->fetchColumn())fail('Преподаватель не найден.',404);
        $name=textValue($data,'name',160,true);$note=textValue($data,'note',4000);$access=textValue($data,'access_type',30,true);
        if(!in_array($access,['early_access','subscription'],true))fail('Некорректный статус подписки.');
        $until=validDate(textValue($data,'subscription_until',10));
        $active=$data['active']??null;if(!is_bool($active))fail('Некорректный статус доступа.');
        if($teacherId===$ownerId){$access='owner';$until='';$active=true;}
        $db->exec('BEGIN IMMEDIATE');
        try{
            run($db,'UPDATE users SET name=?,active=?,auth_version=auth_version+CASE WHEN active<>? THEN 1 ELSE 0 END WHERE id=?',[$name,(int)$active,(int)$active,$teacherId]);
            run($db,"INSERT INTO teacher_accounts(teacher_id,access_type,subscription_until,note) VALUES(?,?,NULLIF(?,''),?) ON CONFLICT(teacher_id) DO UPDATE SET access_type=excluded.access_type,subscription_until=excluded.subscription_until,note=excluded.note,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now')",[$teacherId,$access,$until,$note]);
            if(!$active)run($db,'DELETE FROM remember_tokens WHERE user_id=?',[$teacherId]);
            $db->exec('COMMIT');
        }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        reply(['ok'=>true]);
    }
    if($action==='owner_teacher_delete'){
        requireOwner($db,$user);$teacherId=idValue($data,'id');$ownerId=ownerUserId($db);
        if($teacherId===$ownerId)fail('Аккаунт владельца удалить нельзя.',409);
        if(!run($db,"SELECT 1 FROM users WHERE id=? AND role='admin' AND deleted_at IS NULL",[$teacherId])->fetchColumn())fail('Преподаватель не найден.',404);
        $db->exec('BEGIN IMMEDIATE');
        try{
            run($db,"UPDATE users SET active=0,auth_version=auth_version+1,deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$teacherId]);
            run($db,'DELETE FROM remember_tokens WHERE user_id=?',[$teacherId]);
            run($db,'DELETE FROM push_subscriptions WHERE user_id=?',[$teacherId]);
            run($db,'DELETE FROM editor_presence_context WHERE user_id=?',[$teacherId]);
            run($db,'DELETE FROM whiteboard_presence WHERE user_id=?',[$teacherId]);
            run($db,"UPDATE meetings SET status='ended',ended_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE teacher_id=? AND status='active'",[$teacherId]);
            $db->exec('COMMIT');
        }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        reply(['ok'=>true]);
    }
    if ($action === 'state') {
        $contexts=$user['role']==='student'?studentContexts($db,$user):[];
        $activeTeacherId=activeTeacherId($db,$user);
        if ($user['role'] === 'admin') {
            $canManageTeachers = (int)$user['id'] === ownerUserId($db);
            $teachers = $canManageTeachers ? $db->query("SELECT id,name,login,role,active,created_at FROM users WHERE role='admin' AND deleted_at IS NULL ORDER BY name,id")->fetchAll() : [];
            $students = run($db,"SELECT u.id,u.name,u.login,u.role,u.teacher_id,u.active,u.created_at,st.subject FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL ORDER BY u.active DESC,u.name",[$user['id']])->fetchAll();
            $tasks = run($db,'SELECT tasks.*,users.name AS student_name FROM tasks JOIN users ON tasks.student_id=users.id WHERE tasks.teacher_id=? AND tasks.deleted_at IS NULL AND users.deleted_at IS NULL ORDER BY tasks.updated_at DESC,tasks.id DESC',[$user['id']])->fetchAll();
            $homeworks = run($db,"SELECT h.*,u.name AS student_name,(SELECT COUNT(DISTINCT CASE WHEN q.part_number IN (19,20,21) AND q.bank_item_id IS NOT NULL THEN 'bank:'||q.bank_item_id ELSE 'question:'||q.id END) FROM homework_questions q WHERE q.homework_id=h.id) AS question_count,(SELECT COUNT(*) FROM homework_questions q WHERE q.homework_id=h.id) AS part_count,(SELECT COUNT(*) FROM homework_questions q WHERE q.homework_id=h.id AND (trim(q.answer_text)<>'' OR trim(q.code_text)<>'' OR EXISTS(SELECT 1 FROM homework_files f WHERE f.question_id=q.id AND f.deleted=0))) AS answered_count FROM homeworks h JOIN users u ON h.student_id=u.id WHERE h.created_by=? AND h.deleted_at IS NULL AND u.deleted_at IS NULL ORDER BY h.updated_at DESC,h.id DESC",[$user['id']])->fetchAll();
        } else {
            $canManageTeachers = false; $teachers = []; $students = []; $tasks = run($db,'SELECT tasks.*,? AS student_name FROM tasks WHERE student_id=? AND teacher_id=? AND deleted_at IS NULL ORDER BY updated_at DESC,id DESC',[$user['name'],$user['id'],$activeTeacherId])->fetchAll();
            $homeworks = run($db,"SELECT h.*,? AS student_name,(SELECT COUNT(DISTINCT CASE WHEN q.part_number IN (19,20,21) AND q.bank_item_id IS NOT NULL THEN 'bank:'||q.bank_item_id ELSE 'question:'||q.id END) FROM homework_questions q WHERE q.homework_id=h.id) AS question_count,(SELECT COUNT(*) FROM homework_questions q WHERE q.homework_id=h.id) AS part_count,(SELECT COUNT(*) FROM homework_questions q WHERE q.homework_id=h.id AND (trim(q.answer_text)<>'' OR trim(q.code_text)<>'' OR EXISTS(SELECT 1 FROM homework_files f WHERE f.question_id=q.id AND f.deleted=0))) AS answered_count FROM homeworks h WHERE h.student_id=? AND h.created_by=? AND h.deleted_at IS NULL ORDER BY h.updated_at DESC,h.id DESC",[$user['name'],$user['id'],$activeTeacherId])->fetchAll();
        }
        $files = $user['role'] === 'admin'
            ? run($db,'SELECT a.id,a.task_id,a.kind,a.name,a.relative_path,a.size,a.created_at FROM attachments a JOIN tasks t ON t.id=a.task_id WHERE t.teacher_id=? AND a.deleted=0 AND t.deleted_at IS NULL ORDER BY a.id',[$user['id']])->fetchAll()
            : run($db,'SELECT a.id,a.task_id,a.kind,a.name,a.relative_path,a.size,a.created_at FROM attachments a JOIN tasks t ON t.id=a.task_id WHERE a.deleted=0 AND t.deleted_at IS NULL AND t.student_id=? AND t.teacher_id=? ORDER BY a.id',[$user['id'],$activeTeacherId])->fetchAll();
        $byTask=[]; foreach ($files as $file) $byTask[$file['task_id']][]=$file;
        foreach ($tasks as &$item) $item['attachments']=$byTask[$item['id']] ?? [];
        unset($item);
        $meeting=$user['role']==='student'?run($db,"SELECT id,status,expires_at,created_at FROM meetings WHERE student_id=? AND teacher_id=? AND status='active' AND expires_at>? ORDER BY id DESC LIMIT 1",[$user['id'],$activeTeacherId,time()])->fetch()?:null:null;
        $relations=$canManageTeachers?run($db,'SELECT st.student_id,st.teacher_id,st.subject,u.name AS teacher_name FROM student_teachers st JOIN users u ON u.id=st.teacher_id ORDER BY st.student_id,u.name')->fetchAll():[];
        reply(['user'=>publicUser($user),'access_status'=>teacherAccessStatus($db,$user),'can_manage_teachers'=>$canManageTeachers,'teachers'=>$teachers,'students'=>$students,'tasks'=>$tasks,'homeworks'=>$homeworks,'meeting'=>$meeting,'contexts'=>$contexts,'active_teacher_id'=>$activeTeacherId,'student_teachers'=>$relations]);
    }
    if ($action === 'change_password') {
        $old = textValue($data,'old_password',72,true);
        if (!password_verify($old,$user['password_hash'])) fail('Текущий пароль неверный.');
        $new = passwordValue($data);
        run($db,'UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?',[password_hash($new,PASSWORD_DEFAULT),$user['id']]);
        run($db,'DELETE FROM remember_tokens WHERE user_id=?',[$user['id']]);
        setcookie($rememberCookie,'',['expires'=>time()-3600,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
        $_SESSION['auth_version']++; session_regenerate_id(true); reply(['ok'=>true]);
    }
    if ($action === 'create_student') {
        requireAdmin($user);
        $name = textValue($data,'name',160,true); $login = strtolower(textValue($data,'login',64,true));
        if (!preg_match('/^[a-z0-9._-]{3,64}$/D',$login)) fail('Логин: от 3 до 64 латинских букв, цифр, точек, дефисов или подчёркиваний.');
        if (run($db,'SELECT id FROM users WHERE login=?',[$login])->fetch()) fail('Этот логин уже занят.');
        $password = bin2hex(random_bytes(8));
        $subject=textValue($data,'subject',100)?:'Информатика';
        $db->exec('BEGIN IMMEDIATE');
        try{run($db,"INSERT INTO users(name,login,password_hash,role,teacher_id) VALUES(?,?,?,'student',?)",[$name,$login,password_hash($password,PASSWORD_DEFAULT),$user['id']]);$studentId=(int)$db->lastInsertId();run($db,'INSERT INTO student_teachers(student_id,teacher_id,subject) VALUES(?,?,?)',[$studentId,$user['id'],$subject]);$db->exec('COMMIT');}catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        reply(['id'=>$studentId,'name'=>$name,'login'=>$login,'role'=>'student','password'=>$password],201);
    }
    if ($action === 'student_teacher_add') {
        requireOwner($db,$user);$studentId=idValue($data,'student_id');$teacherId=idValue($data,'teacher_id');$subject=textValue($data,'subject',100,true);
        if(!run($db,"SELECT 1 FROM users WHERE id=? AND role='student' AND deleted_at IS NULL",[$studentId])->fetchColumn())fail('Ученик не найден.',404);
        if(!run($db,"SELECT 1 FROM users WHERE id=? AND role='admin' AND active=1 AND deleted_at IS NULL",[$teacherId])->fetchColumn())fail('Преподаватель не найден.',404);
        run($db,"INSERT INTO student_teachers(student_id,teacher_id,subject) VALUES(?,?,?) ON CONFLICT(student_id,teacher_id) DO UPDATE SET subject=excluded.subject",[$studentId,$teacherId,$subject]);
        reply(['ok'=>true]);
    }
    if ($action === 'rename_student') {
        requireAdmin($user); $id=idValue($data,'id');
        requirePrimaryStudent($db,$user,$id);
        $name=textValue($data,'name',160,true);
        run($db,'UPDATE users SET name=? WHERE id=?',[$name,$id]);
        reply(['ok'=>true,'name'=>$name]);
    }
    if ($action === 'create_teacher') {
        requireOwner($db,$user);
        $name = textValue($data,'name',160,true); $login = strtolower(textValue($data,'login',64,true));
        if (!preg_match('/^[a-z0-9._-]{3,64}$/D',$login)) fail('Логин: от 3 до 64 латинских букв, цифр, точек, дефисов или подчёркиваний.');
        if (run($db,'SELECT id FROM users WHERE login=?',[$login])->fetch()) fail('Этот логин уже занят.');
        $password = bin2hex(random_bytes(8));
        run($db,"INSERT INTO users(name,login,password_hash,role) VALUES(?,?,?,'admin')",[$name,$login,password_hash($password,PASSWORD_DEFAULT)]);
        $teacherId=(int)$db->lastInsertId();
        run($db,"INSERT INTO teacher_accounts(teacher_id,access_type) VALUES(?,'early_access')",[$teacherId]);
        reply(['id'=>$teacherId,'name'=>$name,'login'=>$login,'role'=>'admin','password'=>$password],201);
    }
    if ($action === 'reset_teacher_password') {
        requireOwner($db,$user); $id=idValue($data,'id');
        if ($id === (int)$user['id']) fail('Свой пароль можно изменить в настройках профиля.',409);
        $teacher=run($db,"SELECT id,name,login FROM users WHERE id=? AND role='admin' AND deleted_at IS NULL",[$id])->fetch();
        if(!$teacher)fail('Преподаватель не найден.',404);
        $password=bin2hex(random_bytes(8));
        $db->exec('BEGIN IMMEDIATE');
        try{
            run($db,'UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
            run($db,'DELETE FROM remember_tokens WHERE user_id=?',[$id]);
            $db->exec('COMMIT');
        }catch(Throwable $error){if($db->inTransaction())$db->exec('ROLLBACK');throw $error;}
        reply(['id'=>$id,'login'=>$teacher['login'],'name'=>$teacher['name'],'role'=>'admin','password'=>$password]);
    }
    if ($action === 'student_access' || $action === 'reset_password') {
        requireAdmin($user); $id = idValue($data,'id');
        $student = requirePrimaryStudent($db,$user,$id);
        if ($action === 'student_access') {
            if (!is_bool($data['active'] ?? null)) fail('Некорректный статус доступа.');
            run($db,'UPDATE users SET active=?,auth_version=auth_version+1 WHERE id=?',[(int)$data['active'],$id]); reply(['ok'=>true]);
        }
        $password = bin2hex(random_bytes(8));
        run($db,'UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
        reply(['login'=>$student['login'],'name'=>$student['name'],'password'=>$password]);
    }
    if ($action === 'delete_student') {
        requireAdmin($user); $id = idValue($data,'id');
        $student = requirePrimaryStudent($db,$user,$id);
        $db->exec('BEGIN IMMEDIATE');
        try {
            run($db,"UPDATE users SET active=0,auth_version=auth_version+1,deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=? AND deleted_at IS NULL",[$id]);
            run($db,"UPDATE tasks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE student_id=? AND deleted_at IS NULL",[$id]);
            run($db,"UPDATE homeworks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE student_id=? AND deleted_at IS NULL",[$id]);
            $db->exec('COMMIT');
        } catch (Throwable $error) { $db->exec('ROLLBACK'); throw $error; }
        reply(['ok'=>true]);
    }
    if ($action === 'update_recipients') {
        requireAdmin($user); $id=idValue($data,'id');
        $source=run($db,'SELECT t.* FROM tasks t JOIN users s ON s.id=t.student_id WHERE t.id=? AND t.teacher_id=? AND t.deleted_at IS NULL AND s.deleted_at IS NULL',[$id,$user['id']])->fetch();
        if (!$source) fail('Задание не найдено.',404);
        $rawIds=$data['student_ids'] ?? [];
        if (!is_array($rawIds)||!$rawIds||count($rawIds)>200) fail('Выберите от 1 до 200 учеников.');
        $studentIds=[]; foreach($rawIds as $rawId){$studentId=filter_var($rawId,FILTER_VALIDATE_INT);if($studentId===false||$studentId<1)fail('Некорректный ученик.');$studentIds[]=(int)$studentId;}
        $studentIds=array_values(array_unique($studentIds));
        $current=!empty($source['group_id'])
            ? run($db,'SELECT t.* FROM tasks t JOIN users s ON s.id=t.student_id WHERE t.group_id=? AND t.teacher_id=? AND t.deleted_at IS NULL AND s.deleted_at IS NULL',[$source['group_id'],$user['id']])->fetchAll()
            : [$source];
        $currentByStudent=[]; foreach($current as $task)$currentByStudent[(int)$task['student_id']]=$task;
        $marks=implode(',',array_fill(0,count($studentIds),'?'));
        $selectedStudents=run($db,"SELECT u.id,u.active FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.id IN ($marks) AND u.role='student' AND st.teacher_id=? AND u.deleted_at IS NULL",array_merge($studentIds,[$user['id']]))->fetchAll();
        if(count($selectedStudents)!==count($studentIds))fail('Один из учеников не найден.',404);
        foreach($selectedStudents as $student)if(!(int)$student['active']&&!isset($currentByStudent[(int)$student['id']]))fail('Сначала возобновите доступ выбранному ученику.');
        $groupId=count($studentIds)>1?($source['group_id']?:bin2hex(random_bytes(12))):null;
        $materials=run($db,"SELECT * FROM attachments WHERE task_id=? AND kind='material' AND deleted=0 ORDER BY id",[$source['id']])->fetchAll();
        $createdFiles=[];$resultIds=[];
        $db->exec('BEGIN IMMEDIATE');
        try{
            foreach($currentByStudent as $studentId=>$task){
                if(in_array($studentId,$studentIds,true)){
                    run($db,'UPDATE tasks SET group_id=?,updated_at=strftime(\'%Y-%m-%dT%H:%M:%SZ\',\'now\') WHERE id=?',[$groupId,$task['id']]);
                    $resultIds[$studentId]=(int)$task['id'];
                }else run($db,"UPDATE tasks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$task['id']]);
            }
            foreach($studentIds as $studentId){
                if(isset($resultIds[$studentId]))continue;
                run($db,'INSERT INTO tasks(student_id,teacher_id,title,subject,description,resource_url,due_date,max_score,group_id) VALUES(?,?,?,?,?,?,?,?,?)',[$studentId,$user['id'],$source['title'],$source['subject'],$source['description'],$source['resource_url'],$source['due_date'],$source['max_score'],$groupId]);
                $newId=(int)$db->lastInsertId();$resultIds[$studentId]=$newId;
                foreach($materials as $material){
                    $from=$private.'/uploads/'.$material['storage_name'];
                    if(!is_file($from))throw new RuntimeException('Missing source attachment');
                    $storage=bin2hex(random_bytes(24)).'.bin';$to=$private.'/uploads/'.$storage;
                    if(!copy($from,$to))throw new RuntimeException('Cannot copy attachment');
                    chmod($to,0600);$createdFiles[]=$to;
                    run($db,'INSERT INTO attachments(task_id,uploader_id,kind,name,storage_name,size,relative_path) VALUES(?,?,?,?,?,?,?)',[$newId,$user['id'],'material',$material['name'],$storage,$material['size'],$material['relative_path']?:$material['name']]);
                }
            }
            $db->exec('COMMIT');
        }catch(Throwable $error){$db->exec('ROLLBACK');foreach($createdFiles as $path)if(is_file($path))unlink($path);throw $error;}
        $ids=array_map(fn($studentId)=>$resultIds[$studentId],$studentIds);
        reply(['ok'=>true,'id'=>$ids[0],'ids'=>$ids,'count'=>count($ids),'group_id'=>$groupId]);
    }
    if ($action === 'save_task') {
        requireAdmin($user);
        $title = textValue($data,'title',250,true); $subject = textValue($data,'subject',100,true); $description = textValue($data,'description',20000,true);
        $resource = validLink(textValue($data,'resource_url',2000)); $due = validDate(textValue($data,'due_date',10));
        $max = filter_var($data['max_score'] ?? null,FILTER_VALIDATE_INT);
        if ($max === false || $max < 1 || $max > 1000) fail('Максимальный балл: от 1 до 1000.');
        if (!empty($data['id'])) {
            $id = idValue($data,'id'); $task = run($db,'SELECT t.* FROM tasks t JOIN users s ON s.id=t.student_id WHERE t.id=? AND t.teacher_id=? AND t.deleted_at IS NULL AND s.deleted_at IS NULL',[$id,$user['id']])->fetch();
            if (!$task) fail('Задание не найдено.',404);
            $studentId = idValue($data,'student_id');
            if ((int)$task['student_id'] !== $studentId) fail('Нельзя перенести историю задания другому ученику. Создайте новое задание.');
            $groupScope = ($data['scope'] ?? '') === 'group' && !empty($task['group_id']);
            $targets = $groupScope
                ? run($db,'SELECT t.id,t.score FROM tasks t JOIN users s ON s.id=t.student_id WHERE t.group_id=? AND t.teacher_id=? AND t.deleted_at IS NULL AND s.deleted_at IS NULL',[$task['group_id'],$user['id']])->fetchAll()
                : [['id'=>$id,'score'=>$task['score']]];
            foreach ($targets as $target) if ($target['score'] !== null && (int)$target['score'] > $max) fail('Максимальный балл меньше уже выставленной оценки.');
            $ids = array_map(fn($target)=>(int)$target['id'],$targets);
            $marks = implode(',',array_fill(0,count($ids),'?'));
            run($db,"UPDATE tasks SET title=?,subject=?,description=?,resource_url=?,due_date=?,max_score=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id IN ($marks)",array_merge([$title,$subject,$description,$resource,$due,$max],$ids));
        } else {
            $rawIds = $data['student_ids'] ?? (isset($data['student_id']) ? [$data['student_id']] : []);
            if (!is_array($rawIds) || !$rawIds || count($rawIds)>200) fail('Выберите от 1 до 200 учеников.');
            $studentIds=[]; foreach ($rawIds as $rawId) {
                $studentId=filter_var($rawId,FILTER_VALIDATE_INT);
                if ($studentId===false || $studentId<1) fail('Некорректный ученик.');
                $studentIds[]=(int)$studentId;
            }
            $studentIds=array_values(array_unique($studentIds));
            $marks=implode(',',array_fill(0,count($studentIds),'?'));
            $found=run($db,"SELECT u.id FROM users u JOIN student_teachers st ON st.student_id=u.id WHERE u.id IN ($marks) AND u.role='student' AND st.teacher_id=? AND u.active=1 AND u.deleted_at IS NULL",array_merge($studentIds,[$user['id']]))->fetchAll();
            if (count($found)!==count($studentIds)) fail('Один из учеников не найден или его доступ приостановлен.',404);
            $groupId=count($studentIds)>1?bin2hex(random_bytes(12)):null; $ids=[];
            $db->exec('BEGIN IMMEDIATE');
            try {
                foreach ($studentIds as $studentId) {
                    run($db,'INSERT INTO tasks(student_id,teacher_id,title,subject,description,resource_url,due_date,max_score,group_id) VALUES(?,?,?,?,?,?,?,?,?)',[$studentId,$user['id'],$title,$subject,$description,$resource,$due,$max,$groupId]);
                    $ids[]=(int)$db->lastInsertId();
                }
                $db->exec('COMMIT');
            } catch (Throwable $error) { $db->exec('ROLLBACK'); throw $error; }
            $id=$ids[0];
        }
        reply(['id'=>$id,'ids'=>$ids,'count'=>count($ids),'group_id'=>$task['group_id'] ?? $groupId ?? null]);
    }
    if ($action === 'delete_task') {
        requireAdmin($user); $id = idValue($data,'id');
        $task=run($db,'SELECT t.group_id FROM tasks t JOIN users s ON s.id=t.student_id WHERE t.id=? AND t.teacher_id=? AND t.deleted_at IS NULL AND s.deleted_at IS NULL',[$id,$user['id']])->fetch();
        if (!$task) fail('Задание не найдено.',404);
        $groupScope=($data['scope'] ?? '')==='group'&&!empty($task['group_id']);
        $changed=$groupScope
            ? run($db,"UPDATE tasks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE group_id=? AND teacher_id=? AND deleted_at IS NULL",[$task['group_id'],$user['id']])
            : run($db,"UPDATE tasks SET deleted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=? AND teacher_id=? AND deleted_at IS NULL",[$id,$user['id']]);
        if (!$changed->rowCount()) fail('Задание не найдено.',404);
        reply(['ok'=>true,'count'=>$changed->rowCount()]);
    }
    if ($action === 'submit' || $action === 'review') {
        $id=idValue($data,'id');
        // Scope the SQL query itself, not just the UI, to the signed-in student.
        $task = $user['role'] === 'admin' ? run($db,'SELECT t.* FROM tasks t JOIN users s ON s.id=t.student_id WHERE t.id=? AND t.teacher_id=? AND t.deleted_at IS NULL AND s.deleted_at IS NULL',[$id,$user['id']])->fetch() : run($db,'SELECT * FROM tasks WHERE id=? AND student_id=? AND teacher_id=? AND deleted_at IS NULL',[$id,$user['id'],activeTeacherId($db,$user)])->fetch();
        if (!$task) fail('Задание не найдено.',404);
        if ($action === 'submit') {
            if ($user['role'] !== 'student') fail('Решение отправляет ученик.',403);
            if (!in_array($task['status'],['assigned','revision'],true)) fail('Эта работа уже отправлена. Для исправления преподаватель должен вернуть её на доработку.',409);
            $solution=textValue($data,'solution',30000); $url=validLink(textValue($data,'solution_url',2000));
            if ($solution === '' && $url === '' && !run($db,"SELECT id FROM attachments WHERE task_id=? AND kind='solution' AND deleted=0 LIMIT 1",[$id])->fetch()) fail('Добавьте решение: текст, ссылку или файл.');
            run($db,"UPDATE tasks SET solution=?,solution_url=?,status='submitted',submitted_at=strftime('%Y-%m-%dT%H:%M:%SZ','now'),completed_at=NULL,score=NULL,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$solution,$url,$id]);
        } else {
            requireAdmin($user); $status=textValue($data,'status',20,true);
            if (!in_array($status,['done','revision'],true)) fail('Некорректный статус проверки.');
            $feedback=textValue($data,'feedback',20000);
            if ($status === 'revision' && $feedback === '') fail('Напишите, что нужно исправить.');
            $score=$data['score'] ?? null;
            if ($score === '') $score=null;
            if ($score !== null && (filter_var($score,FILTER_VALIDATE_INT) === false || (int)$score < 0 || (int)$score > $task['max_score'])) fail('Балл должен быть от 0 до '.$task['max_score'].'.');
            if ($status === 'revision') $score=null;
            run($db,"UPDATE tasks SET status=?,feedback=?,score=?,completed_at=?,updated_at=strftime('%Y-%m-%dT%H:%M:%SZ','now') WHERE id=?",[$status,$feedback,$score,$status==='done'?gmdate('Y-m-d\TH:i:s\Z'):null,$id]);
        }
        reply(['ok'=>true]);
    }
    fail('Действие не найдено.',404);
} catch (Throwable $error) {
    error_log('Kourage: '.$error->getMessage());
    kourageLog('error action='.($action??'bootstrap').' type='.get_class($error).' message='.str_replace(["\r","\n"],' ',$error->getMessage()));
    $databaseMessage=strtolower($error->getMessage());
    if(str_contains($databaseMessage,'database is locked')||str_contains($databaseMessage,'database is busy')){
        header('Retry-After: 1');
        fail('Сервер занят синхронизацией. Повторите через секунду.',503);
    }
    fail('Не удалось выполнить запрос. Попробуйте ещё раз. Если ошибка повторяется, проверьте журнал ошибок хостинга.',500);
}
