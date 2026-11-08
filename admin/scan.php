<?php
require_once __DIR__ . '/../includes/auth.php';
$school = require_school();
$pdo = db();
$sid = (int)$school['id'];

// ==========================================
// 1. HANDLE IMAGE SCANNING
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'scan') {
    if (!empty($_FILES['register_image']['tmp_name'])) {
        $imagePath = $_FILES['register_image']['tmp_name'];
        $imageData = base64_encode(file_get_contents($imagePath));
        
        // YOUR GOOGLE API KEY
        $apiKey = 'YOUR_API_KEY_HERE'; 

        $payload = json_encode([
            'requests' => [
                [
                    'image' => ['content' => $imageData],
                    'features' => [['type' => 'DOCUMENT_TEXT_DETECTION']]
                ]
            ]
        ]);

        $ch = curl_init("https://vision.googleapis.com/v1/images:annotate?key={$apiKey}");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        $response = curl_exec($ch);
        curl_close($ch);

        $result = json_decode($response, true);
        $rawText = $result['responses'][0]['fullTextAnnotation']['text'] ?? '';
        
        if ($rawText) {
            // Save raw text to session for the parsing step
            $_SESSION['scanned_raw_text'] = $rawText;
        } else {
            set_flash('error', 'Could not read the image. Try a clearer photo.');
        }
        
        header('Location: scan.php');
        exit;
    }
}

// ==========================================
// 2. HANDLE IMPORTING TO DATABASE
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'import') {
    $studentsToImport = $_POST['students'] ?? [];
    $addedCount = 0;
    $skippedCount = 0;

    if (!empty($studentsToImport)) {
        $pdo->beginTransaction();
        try {
            foreach ($studentsToImport as $student) {
                $firstName = trim($student['first_name'] ?? '');
                $surname = trim($student['surname'] ?? '');
                $className = trim($student['class_name'] ?? '');

                if ($firstName && $surname && $className) {
                    // Check for duplicates
                    $check = $pdo->prepare("SELECT id FROM students WHERE school_id = ? AND first_name = ? AND surname = ? AND class_name = ?");
                    $check->execute([$sid, $firstName, $surname, $className]);
                    
                    if ($check->fetch()) {
                        $skippedCount++;
                    } else {
                        $adm = generate_admission_no($pdo, $school['school_name']); 
                        $stmt = $pdo->prepare("INSERT INTO students (school_id, admission_no, surname, first_name, class_name) VALUES (?, ?, ?, ?, ?)");
                        $stmt->execute([$sid, $adm, $surname, $firstName, $className]);
                        $addedCount++;
                    }
                }
            }
            $pdo->commit();
            unset($_SESSION['scanned_raw_text']); // Clear session
            set_flash('success', "Import Complete: $addedCount added, $skippedCount skipped.");
            redirect('admin/students.php');
        } catch (Exception $e) {
            $pdo->rollBack();
            set_flash('error', 'Database Error: ' . $e->getMessage());
            redirect('scan.php');
        }
    }
}

// ==========================================
// 3. SMART PARSER (Converts raw text to grid)
// ==========================================
$parsedStudents = [];
if (!empty($_SESSION['scanned_raw_text'])) {
    $lines = explode("\n", $_SESSION['scanned_raw_text']);
    foreach ($lines as $line) {
        $line = trim($line);
        // Skip empty lines or numbers (like '1.', '2.')
        if (empty($line) || preg_match('/^\d+[\.\)]?\s*$/', $line)) continue;

        // Remove leading numbers like "1. " or "1) "
        $line = preg_replace('/^\d+[\.\)]?\s*/', '', $line);

        // Try to identify the class at the end of the line (e.g., JSS 1A, SS 2B, Primary 4)
        // If found, split the rest into Names
        if (preg_match('/^(.*?)\s+(JSS\s*\d+[A-Z]?|SS\s*\d+[A-Z]?|Primary\s*\d+[A-Z]?|Basic\s*\d+[A-Z]?)$/i', $line, $matches)) {
            $fullName = trim($matches[1]);
            $className = strtoupper(trim($matches[2]));
            
            // Split name into Surname and First Name (assuming last word is surname)
            $nameParts = explode(' ', $fullName);
            if (count($nameParts) > 1) {
                $surname = array_pop($nameParts);
                $firstName = implode(' ', $nameParts);
            } else {
                $surname = $fullName;
                $firstName = '';
            }

            $parsedStudents[] = [
                'surname' => $surname,
                'first_name' => $firstName,
                'class_name' => $className
            ];
        } else {
            // If we can't confidently parse it, dump the whole line into the Surname field for manual fixing
            $parsedStudents[] = [
                'surname' => $line,
                'first_name' => '',
                'class_name' => ''
            ];
        }
    }
}

$pageTitle = 'Smart Scan'; $navType = 'admin';
require __DIR__ . '/../includes/header.php';
?>

<section class="max-w-6xl mx-auto px-4 py-8">
    <h1 class="text-2xl font-extrabold text-royal-900 mb-2">Smart Register Import</h1>
    <p class="text-sm text-slate-500 mb-6">Upload a snapshot of your paper register. Our AI will extract the rows automatically.</p>

    <?= flash_html() ?>

    <!-- SCANNING FORM -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-6 mb-8">
        <form method="post" enctype="multipart/form-data" id="scan-form">
            <input type="hidden" name="action" value="scan">
            <input type="file" name="register_image" accept="image/*" required class="block w-full text-sm text-slate-500 file:mr-4 file:py-3 file:px-6 file:rounded-lg file:border-0 file:text-sm file:font-semibold file:bg-orange-50 file:text-orange-600 hover:file:bg-orange-100 mb-6 border-2 border-dashed border-slate-300 rounded-xl p-8 cursor-pointer">
            <button type="submit" id="scan-btn" class="w-full bg-royal-800 text-white font-bold py-3 px-8 rounded-lg shadow hover:bg-royal-900 transition flex justify-center items-center gap-2">
                <i class="fa-solid fa-camera"></i> Scan Register Image
            </button>
        </form>
    </div>

    <!-- EDITABLE GRID FOR PARSED DATA -->
    <?php if (!empty($parsedStudents)): ?>
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-6">
        <div class="flex justify-between items-end mb-4">
            <div>
                <h2 class="font-bold text-lg text-royal-900">Review Extracted Students</h2>
                <p class="text-sm text-slate-500">We found <strong><?= count($parsedStudents) ?></strong> records. Please fix any AI errors before importing.</p>
            </div>
            <a href="scan.php" class="text-sm text-red-500 hover:underline">Clear & Start Over</a>
        </div>

        <form method="post" id="import-form">
            <input type="hidden" name="action" value="import">
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="bg-slate-100 text-slate-600 uppercase text-xs">
                        <tr>
                            <th class="px-3 py-2 w-10">#</th>
                            <th class="px-3 py-2">Surname</th>
                            <th class="px-3 py-2">First Name</th>
                            <th class="px-3 py-2">Class</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($parsedStudents as $index => $student): ?>
                        <tr class="border-b border-slate-100 hover:bg-slate-50">
                            <td class="px-3 py-2 text-slate-400"><?= $index + 1 ?></td>
                            <td class="px-2 py-1">
                                <input type="text" name="students[<?= $index ?>][surname]" value="<?= e($student['surname']) ?>" class="w-full rounded border border-slate-300 px-2 py-1.5 text-sm focus:border-royal-500 outline-none">
                            </td>
                            <td class="px-2 py-1">
                                <input type="text" name="students[<?= $index ?>][first_name]" value="<?= e($student['first_name']) ?>" class="w-full rounded border border-slate-300 px-2 py-1.5 text-sm focus:border-royal-500 outline-none">
                            </td>
                            <td class="px-2 py-1">
                                <input type="text" name="students[<?= $index ?>][class_name]" value="<?= e($student['class_name']) ?>" class="w-full rounded border border-slate-300 px-2 py-1.5 text-sm focus:border-royal-500 outline-none" placeholder="e.g. JSS 1A">
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <div class="mt-6 flex justify-end">
                <button type="submit" id="import-btn" class="bg-green-600 text-white font-bold py-2.5 px-8 rounded-lg shadow hover:bg-green-700 transition flex items-center gap-2">
                    <i class="fa-solid fa-check"></i> Import All Valid Students
                </button>
            </div>
        </form>
    </div>
    <?php endif; ?>
</section>

<!-- JAVASCRIPT TO LOCK BUTTONS -->
<script>
document.getElementById('scan-form').addEventListener('submit', function() {
    var btn = document.getElementById('scan-btn');
    btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Scanning (This takes a few seconds)...';
    btn.disabled = true;
    btn.classList.add('opacity-70', 'cursor-not-allowed');
});

<?php if (!empty($parsedStudents)): ?>
document.getElementById('import-form').addEventListener('submit', function() {
    var btn = document.getElementById('import-btn');
    btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Saving to Database...';
    btn.disabled = true;
    btn.classList.add('opacity-70', 'cursor-not-allowed');
});
<?php endif; ?>
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
