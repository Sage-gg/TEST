<?php
require_once 'db.php';

// Check authentication
requireLogin();

// Enable error reporting for debugging (remove in production)
error_reporting(E_ALL);
ini_set('display_errors', 0); // Don't display errors in output
ini_set('log_errors', 1);

// Check if TCPDF is available, if not use FPDF as fallback
$useTCPDF = class_exists('TCPDF');
$useFPDF = class_exists('FPDF');

if (!$useTCPDF && !$useFPDF) {
    // Include TCPDF library - adjust path as needed
    $tcpdfPath = __DIR__ . '/vendor/tecnickcom/tcpdf/tcpdf.php';
    $fpdfPath = __DIR__ . '/vendor/fpdf/fpdf.php';
    
    if (file_exists($tcpdfPath)) {
        require_once $tcpdfPath;
        $useTCPDF = true;
    } elseif (file_exists($fpdfPath)) {
        require_once $fpdfPath;
        $useFPDF = true;
    } else {
        // Provide installation instructions
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'PDF library not found. Please install TCPDF using: composer require tecnickcom/tcpdf'
        ]);
        exit;
    }
}

class FinancialPDFExporter {
    private $conn;
    private $pdf;
    private $useTCPDF;
    
    public function __construct($conn) {
        $this->conn = $conn;
        $this->useTCPDF = class_exists('TCPDF');
    }
    
    public function exportReport($reportType, $startDate, $endDate, $additionalParams = []) {
        // Get report data
        $reportData = $this->getReportData($reportType, $startDate, $endDate, $additionalParams);
        
        // Create PDF
        $this->initializePDF($reportType, $startDate, $endDate);
        
        // Generate content based on report type
        switch ($reportType) {
            case 'income_statement':
                $this->generateIncomeStatementPDF($reportData, $startDate, $endDate);
                break;
            case 'balance_sheet':
                $this->generateBalanceSheetPDF($reportData, $endDate);
                break;
            case 'cash_flow':
                $this->generateCashFlowPDF($reportData, $startDate, $endDate);
                break;
            case 'budget_performance':
                $this->generateBudgetPerformancePDF($reportData, $startDate, $endDate);
                break;
            default:
                throw new Exception('Invalid report type');
        }
        
        // Output PDF
        $this->outputPDF($reportType, $startDate, $endDate);
    }
    
    private function initializePDF($reportType, $startDate, $endDate) {
        if ($this->useTCPDF) {
            $this->pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
            
            // Set document information
            $this->pdf->SetCreator('Financial Reporting System');
            $this->pdf->SetAuthor('Your Company Name');
            $this->pdf->SetTitle($this->getReportTitle($reportType));
            
            // Remove default header/footer
            $this->pdf->setPrintHeader(false);
            $this->pdf->setPrintFooter(false);
            
            // Set margins
            $this->pdf->SetMargins(15, 15, 15);
            $this->pdf->SetAutoPageBreak(true, 15);
            
            // Add a page
            $this->pdf->AddPage();
            
        } else {
            // FPDF fallback
            $this->pdf = new FPDF('P', 'mm', 'A4');
            $this->pdf->AddPage();
            $this->pdf->SetMargins(15, 15, 15);
        }
    }
    
    private function getReportData($reportType, $startDate, $endDate, $additionalParams) {
        switch ($reportType) {
            case 'income_statement':
                return $this->getIncomeStatementData($startDate, $endDate);
            case 'balance_sheet':
                return $this->getBalanceSheetData($endDate);
            case 'cash_flow':
                return $this->getCashFlowData($startDate, $endDate);
            case 'budget_performance':
                return $this->getBudgetPerformanceData($startDate, $endDate, $additionalParams);
            default:
                return [];
        }
    }
    
    private function getIncomeStatementData($startDate, $endDate) {
        $data = [
            'revenue' => 0,
            'expenses' => 0,
            'net_income' => 0,
            'revenue_details' => [],
            'expense_details' => []
        ];
        
        // Get revenue
        $revenueQuery = "SELECT client_name, SUM(amount_paid) as total_amount 
                        FROM collections 
                        WHERE DATE(billing_date) BETWEEN ? AND ? 
                        AND payment_status IN ('Paid', 'Partial')
                        GROUP BY client_name
                        ORDER BY total_amount DESC";
        
        $stmt = $this->conn->prepare($revenueQuery);
        $stmt->bind_param('ss', $startDate, $endDate);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $data['revenue_details'][] = $row;
            $data['revenue'] += floatval($row['total_amount']);
        }
        
        // Get expenses
        $expenseQuery = "SELECT category, SUM(amount + COALESCE(tax_amount, 0)) as total_amount 
                        FROM expenses 
                        WHERE DATE(expense_date) BETWEEN ? AND ? 
                        AND status = 'Approved'
                        GROUP BY category
                        ORDER BY total_amount DESC";
        
        $stmt = $this->conn->prepare($expenseQuery);
        $stmt->bind_param('ss', $startDate, $endDate);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $data['expense_details'][] = $row;
            $data['expenses'] += floatval($row['total_amount']);
        }
        
        $data['net_income'] = $data['revenue'] - $data['expenses'];
        
        return $data;
    }
    
    private function getBalanceSheetData($asOfDate) {
        $data = [
            'assets' => [],
            'liabilities' => [],
            'equity' => [],
            'total_assets' => 0,
            'total_liabilities' => 0,
            'total_equity' => 0
        ];
        
        // Get assets
        $assetsQuery = "SELECT coa.account_name, coa.account_code,
                        COALESCE(SUM(je.debit), 0) - COALESCE(SUM(je.credit), 0) as balance
                        FROM chart_of_accounts coa
                        LEFT JOIN journal_entries je ON coa.account_code = je.account_code 
                        AND DATE(je.date) <= ?
                        WHERE coa.account_type = 'Asset' AND coa.status = 'Active'
                        GROUP BY coa.account_code, coa.account_name
                        HAVING balance != 0
                        ORDER BY coa.account_code";
        
        $stmt = $this->conn->prepare($assetsQuery);
        $stmt->bind_param('s', $asOfDate);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $data['assets'][] = $row;
            $data['total_assets'] += floatval($row['balance']);
        }
        
        // Similar queries for liabilities and equity...
        
        return $data;
    }
    
    private function getCashFlowData($startDate, $endDate) {
        // Implement cash flow data retrieval
        return [
            'operating' => 0,
            'investing' => 0,
            'financing' => 0,
            'net_cash_flow' => 0
        ];
    }
    
    private function getBudgetPerformanceData($startDate, $endDate, $params) {
        $data = [];
        
        $query = "SELECT period, department, cost_center, 
                  amount_allocated, amount_used, 
                  (amount_allocated - amount_used) as remaining,
                  ROUND((amount_used / amount_allocated * 100), 2) as utilization_percentage,
                  approval_status
                  FROM budgets 
                  WHERE DATE(period_start) >= ? AND DATE(period_end) <= ?";
        
        if (isset($params['department_filter']) && !empty($params['department_filter'])) {
            $query .= " AND department = ?";
        }
        
        $query .= " ORDER BY department, cost_center";
        
        $stmt = $this->conn->prepare($query);
        
        if (isset($params['department_filter']) && !empty($params['department_filter'])) {
            $stmt->bind_param('sss', $startDate, $endDate, $params['department_filter']);
        } else {
            $stmt->bind_param('ss', $startDate, $endDate);
        }
        
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $data[] = $row;
        }
        
        return $data;
    }
    
    private function generateIncomeStatementPDF($data, $startDate, $endDate) {
        if ($this->useTCPDF) {
            // Header
            $this->pdf->SetFont('helvetica', 'B', 16);
            $this->pdf->Cell(0, 10, 'INCOME STATEMENT', 0, 1, 'C');
            
            $this->pdf->SetFont('helvetica', '', 10);
            $this->pdf->Cell(0, 5, 'Period: ' . date('F d, Y', strtotime($startDate)) . ' to ' . date('F d, Y', strtotime($endDate)), 0, 1, 'C');
            $this->pdf->Ln(5);
            
            // Revenue Section
            $this->pdf->SetFont('helvetica', 'B', 12);
            $this->pdf->Cell(0, 7, 'REVENUE', 0, 1);
            
            $this->pdf->SetFont('helvetica', '', 10);
            foreach ($data['revenue_details'] as $item) {
                $this->pdf->Cell(140, 6, '  ' . $item['client_name'], 0, 0);
                $this->pdf->Cell(40, 6, $this->formatCurrency($item['total_amount']), 0, 1, 'R');
            }
            
            $this->pdf->SetFont('helvetica', 'B', 10);
            $this->pdf->Cell(140, 7, 'Total Revenue', 'T', 0);
            $this->pdf->Cell(40, 7, $this->formatCurrency($data['revenue']), 'T', 1, 'R');
            $this->pdf->Ln(3);
            
            // Expenses Section
            $this->pdf->SetFont('helvetica', 'B', 12);
            $this->pdf->Cell(0, 7, 'EXPENSES', 0, 1);
            
            $this->pdf->SetFont('helvetica', '', 10);
            foreach ($data['expense_details'] as $item) {
                $this->pdf->Cell(140, 6, '  ' . $item['category'], 0, 0);
                $this->pdf->Cell(40, 6, $this->formatCurrency($item['total_amount']), 0, 1, 'R');
            }
            
            $this->pdf->SetFont('helvetica', 'B', 10);
            $this->pdf->Cell(140, 7, 'Total Expenses', 'T', 0);
            $this->pdf->Cell(40, 7, $this->formatCurrency($data['expenses']), 'T', 1, 'R');
            $this->pdf->Ln(3);
            
            // Net Income
            $this->pdf->SetFont('helvetica', 'B', 12);
            $this->pdf->SetFillColor(240, 240, 240);
            $this->pdf->Cell(140, 8, 'NET INCOME', 1, 0, '', true);
            $this->pdf->Cell(40, 8, $this->formatCurrency($data['net_income']), 1, 1, 'R', true);
        }
    }
    
    private function generateBalanceSheetPDF($data, $asOfDate) {
        if ($this->useTCPDF) {
            // Header
            $this->pdf->SetFont('helvetica', 'B', 16);
            $this->pdf->Cell(0, 10, 'BALANCE SHEET', 0, 1, 'C');
            
            $this->pdf->SetFont('helvetica', '', 10);
            $this->pdf->Cell(0, 5, 'As of: ' . date('F d, Y', strtotime($asOfDate)), 0, 1, 'C');
            $this->pdf->Ln(5);
            
            // Assets
            $this->pdf->SetFont('helvetica', 'B', 12);
            $this->pdf->Cell(0, 7, 'ASSETS', 0, 1);
            
            $this->pdf->SetFont('helvetica', '', 10);
            foreach ($data['assets'] as $item) {
                $this->pdf->Cell(140, 6, '  ' . $item['account_name'], 0, 0);
                $this->pdf->Cell(40, 6, $this->formatCurrency($item['balance']), 0, 1, 'R');
            }
            
            $this->pdf->SetFont('helvetica', 'B', 10);
            $this->pdf->Cell(140, 7, 'Total Assets', 'T', 0);
            $this->pdf->Cell(40, 7, $this->formatCurrency($data['total_assets']), 'T', 1, 'R');
            $this->pdf->Ln(5);
            
            // Liabilities and Equity sections would follow similar pattern
        }
    }
    
    private function generateCashFlowPDF($data, $startDate, $endDate) {
        if ($this->useTCPDF) {
            $this->pdf->SetFont('helvetica', 'B', 16);
            $this->pdf->Cell(0, 10, 'CASH FLOW STATEMENT', 0, 1, 'C');
            
            $this->pdf->SetFont('helvetica', '', 10);
            $this->pdf->Cell(0, 5, 'Period: ' . date('F d, Y', strtotime($startDate)) . ' to ' . date('F d, Y', strtotime($endDate)), 0, 1, 'C');
            $this->pdf->Ln(5);
            
            // Cash flow sections
            $this->pdf->SetFont('helvetica', '', 10);
            $this->pdf->Cell(140, 6, 'Cash from Operating Activities', 0, 0);
            $this->pdf->Cell(40, 6, $this->formatCurrency($data['operating']), 0, 1, 'R');
            
            $this->pdf->Cell(140, 6, 'Cash from Investing Activities', 0, 0);
            $this->pdf->Cell(40, 6, $this->formatCurrency($data['investing']), 0, 1, 'R');
            
            $this->pdf->Cell(140, 6, 'Cash from Financing Activities', 0, 0);
            $this->pdf->Cell(40, 6, $this->formatCurrency($data['financing']), 0, 1, 'R');
            
            $this->pdf->Ln(3);
            $this->pdf->SetFont('helvetica', 'B', 10);
            $this->pdf->SetFillColor(240, 240, 240);
            $this->pdf->Cell(140, 8, 'NET CASH FLOW', 1, 0, '', true);
            $this->pdf->Cell(40, 8, $this->formatCurrency($data['net_cash_flow']), 1, 1, 'R', true);
        }
    }
    
    private function generateBudgetPerformancePDF($data, $startDate, $endDate) {
        if ($this->useTCPDF) {
            $this->pdf->SetFont('helvetica', 'B', 16);
            $this->pdf->Cell(0, 10, 'BUDGET PERFORMANCE REPORT', 0, 1, 'C');
            
            $this->pdf->SetFont('helvetica', '', 10);
            $this->pdf->Cell(0, 5, 'Period: ' . date('F d, Y', strtotime($startDate)) . ' to ' . date('F d, Y', strtotime($endDate)), 0, 1, 'C');
            $this->pdf->Ln(5);
            
            // Table header
            $this->pdf->SetFont('helvetica', 'B', 9);
            $this->pdf->SetFillColor(200, 200, 200);
            $this->pdf->Cell(30, 7, 'Department', 1, 0, 'C', true);
            $this->pdf->Cell(35, 7, 'Cost Center', 1, 0, 'C', true);
            $this->pdf->Cell(30, 7, 'Allocated', 1, 0, 'C', true);
            $this->pdf->Cell(30, 7, 'Used', 1, 0, 'C', true);
            $this->pdf->Cell(25, 7, 'Remaining', 1, 0, 'C', true);
            $this->pdf->Cell(20, 7, 'Util. %', 1, 0, 'C', true);
            $this->pdf->Cell(20, 7, 'Status', 1, 1, 'C', true);
            
            // Table data
            $this->pdf->SetFont('helvetica', '', 8);
            foreach ($data as $row) {
                $this->pdf->Cell(30, 6, substr($row['department'], 0, 12), 1, 0);
                $this->pdf->Cell(35, 6, substr($row['cost_center'], 0, 15), 1, 0);
                $this->pdf->Cell(30, 6, $this->formatCurrency($row['amount_allocated']), 1, 0, 'R');
                $this->pdf->Cell(30, 6, $this->formatCurrency($row['amount_used']), 1, 0, 'R');
                $this->pdf->Cell(25, 6, $this->formatCurrency($row['remaining']), 1, 0, 'R');
                $this->pdf->Cell(20, 6, number_format($row['utilization_percentage'], 1) . '%', 1, 0, 'R');
                $this->pdf->Cell(20, 6, substr($row['approval_status'], 0, 8), 1, 1);
            }
        }
    }
    
    private function outputPDF($reportType, $startDate, $endDate) {
        $filename = $this->getReportFilename($reportType, $startDate, $endDate);
        
        if ($this->useTCPDF) {
            // Output PDF directly to browser
            $this->pdf->Output($filename, 'D'); // 'D' = force download
        } else {
            // FPDF output
            $this->pdf->Output('D', $filename);
        }
    }
    
    private function getReportTitle($reportType) {
        $titles = [
            'income_statement' => 'Income Statement',
            'balance_sheet' => 'Balance Sheet',
            'cash_flow' => 'Cash Flow Statement',
            'budget_performance' => 'Budget Performance Report'
        ];
        return $titles[$reportType] ?? 'Financial Report';
    }
    
    private function getReportFilename($reportType, $startDate, $endDate) {
        $title = str_replace(' ', '_', $this->getReportTitle($reportType));
        return $title . '_' . $startDate . '_to_' . $endDate . '.pdf';
    }
    
    private function formatCurrency($amount) {
        return '₱' . number_format(floatval($amount), 2);
    }
}

// Main execution
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Invalid request method');
    }
    
    $action = $_POST['action'] ?? '';
    
    if ($action !== 'exportPDF') {
        throw new Exception('Invalid action');
    }
    
    $reportType = $_POST['report_type'] ?? '';
    $startDate = $_POST['start_date'] ?? '';
    $endDate = $_POST['end_date'] ?? '';
    
    if (empty($reportType) || empty($startDate) || empty($endDate)) {
        throw new Exception('Missing required parameters');
    }
    
    // Additional parameters
    $additionalParams = [
        'budget_period' => $_POST['budget_period'] ?? null,
        'department_filter' => $_POST['department_filter'] ?? null
    ];
    
    // Get database connection
    $conn = getDBConnection();
    
    // Create exporter and generate PDF
    $exporter = new FinancialPDFExporter($conn);
    $exporter->exportReport($reportType, $startDate, $endDate, $additionalParams);
    
} catch (Exception $e) {
    // Return error as JSON
    header('Content-Type: application/json');
    echo json_encode([
        'error' => $e->getMessage()
    ]);
}