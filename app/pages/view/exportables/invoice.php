<?php
require_once("../../../../env.php");
require_once("../../../../core/config.php");
require_once("../../../../core/f.inc.php");
require_once __DIR__ . '/../../../../core/customer_balance.php';
require "../../../../../framework/core/vendor/fpdf/fpdf.php";
date_default_timezone_set('Asia/Kuala_Lumpur');
$user = R::load("sys_user", 1);

function parseInvoiceExportIds($value)
{
    if (!is_scalar($value)) {
        return [];
    }

    $ids = [];
    foreach (explode(',', (string) $value) as $part) {
        $part = trim($part);
        if (ctype_digit($part) && (int) $part > 0) {
            $ids[] = (int) $part;
        }
    }
    return array_values(array_unique($ids));
}

function parseInvoiceTransactionOrder($value)
{
    if (!is_scalar($value)) {
        return [];
    }

    $transactions = [];
    foreach (explode(',', (string) $value) as $part) {
        $segments = explode(':', trim($part), 2);
        if (count($segments) !== 2) {
            continue;
        }
        $type = strtolower(trim($segments[0]));
        $id = trim($segments[1]);
        if (!in_array($type, ['invoice', 'payment'], true) || !ctype_digit($id) || (int) $id <= 0) {
            continue;
        }
        $transactions[] = ['type' => $type, 'id' => (int) $id];
    }
    return $transactions;
}

$invoiceIds = parseInvoiceExportIds(isset($_GET['id']) ? $_GET['id'] : '');
$paymentIds = parseInvoiceExportIds(isset($_GET['payment_ids']) ? $_GET['payment_ids'] : '');
$isSalesInvoice = isset($_GET['sales_invoice']) && $_GET['sales_invoice'] == '1';
if ($isSalesInvoice) {
    $paymentIds = [];
}
$customerId = isset($_GET['customer_id']) ? (int) $_GET['customer_id'] : 0;
if (!$customerId && $invoiceIds) {
    $customerId = (int) R::load('invoice', $invoiceIds[0])->customer_id;
}
if (!$customerId && $paymentIds) {
    $customerId = (int) R::load('collection', $paymentIds[0])->customer_id;
}
if ($customerId > 0) {
    if ($invoiceIds) {
        $validInvoices = R::find('invoice', 'customer_id=? AND id IN (' . implode(',', $invoiceIds) . ')', [$customerId]);
        $validInvoiceIds = array_map('intval', array_keys($validInvoices));
        $invoiceIds = array_values(array_intersect($invoiceIds, $validInvoiceIds));
    }
    if ($paymentIds) {
        $validPayments = R::find('collection', 'customer_id=? AND id IN (' . implode(',', $paymentIds) . ')', [$customerId]);
        $validPaymentIds = array_map('intval', array_keys($validPayments));
        $paymentIds = array_values(array_intersect($paymentIds, $validPaymentIds));
    }
}
if ($customerId <= 0 || (!$invoiceIds && !$paymentIds)) {
    http_response_code(400);
    exit('Select at least one invoice or payment for a valid customer.');
}

$transactionOrder = parseInvoiceTransactionOrder(isset($_GET['transaction_order']) ? $_GET['transaction_order'] : '');
$statementTransactions = [];
$allowedInvoices = array_fill_keys($invoiceIds, true);
$allowedPayments = array_fill_keys($paymentIds, true);
$seenInvoices = [];
$seenPayments = [];
foreach ($transactionOrder as $transaction) {
    $transactionId = $transaction['id'];
    if ($transaction['type'] === 'invoice' && isset($allowedInvoices[$transactionId]) && !isset($seenInvoices[$transactionId])) {
        $statementTransactions[] = ['type' => 'invoice', 'id' => $transactionId];
        $seenInvoices[$transactionId] = true;
    } elseif ($transaction['type'] === 'payment' && isset($allowedPayments[$transactionId]) && !isset($seenPayments[$transactionId])) {
        $statementTransactions[] = ['type' => 'payment', 'id' => $transactionId];
        $seenPayments[$transactionId] = true;
    }
}
foreach ($invoiceIds as $invoiceId) {
    if (!isset($seenInvoices[$invoiceId])) {
        $statementTransactions[] = ['type' => 'invoice', 'id' => $invoiceId];
    }
}
foreach ($paymentIds as $paymentId) {
    if (!isset($seenPayments[$paymentId])) {
        $statementTransactions[] = ['type' => 'payment', 'id' => $paymentId];
    }
}

$showOutstandingBalance = !$isSalesInvoice;
$outstandingBalance = 0;
if ($showOutstandingBalance) {
    $outstandingBalance = isset($_GET['opening_balance']) && is_numeric($_GET['opening_balance'])
        ? (float) $_GET['opening_balance']
        : \customerLedgerBalance($customerId);
}
$documentLabel = $isSalesInvoice ? 'Invoice No:' : 'Document No:';
$documentPrefix = $isSalesInvoice ? 'INV' : 'DOC';
$documentNo = $invoiceIds
    ? $documentPrefix . zerofill($invoiceIds[0], 5) . '-D'
    : 'OR' . zerofill($paymentIds[0], 5);
$ref = $invoiceIds
    ? implode(',', $invoiceIds)
    : 'OR' . implode(',', $paymentIds);
$documentDate = '';
if ($invoiceIds) {
    $firstInvoice = R::load('invoice', $invoiceIds[0]);
    $documentDate = $firstInvoice->invoice_date;
} elseif ($paymentIds) {
    $firstPayment = R::load('collection', $paymentIds[0]);
    $documentDate = nn($firstPayment->payment_date) ? $firstPayment->payment_date : $firstPayment->date;
}
$users = userList();
$total = 0;
$font1 = 'Anton';
$font2 = 'Arial';
define('COMPANY', '');
define('REG_NO', '');
define('ADDRESS_1', '');
define('ADDRESS_2', '');
class PDF extends FPDF
{
    // Load data
    function Header()
    {
        global $base;
        global $font1;
        global $font2;
        global $ref, $documentLabel, $documentNo;
        global $object;
        global $company;
        global $customer;
        $this->AddFont($font1);
        $pageWidth = 210;
        $pageHeight = 148;
        $margin = 5;
        global $object;
        //$header = "../../images/header.jpg";
        $title = "INVOICE";
        //$this->Image($header,15,6, 180);
        $this->Image("../../../../assets/header.jpg", 0, 0, 210);
        //$this->Image("$base".APP."/assets/qrcode_{$object->company}.png", 10, 95, 20);

        // Arial bold 15
        // $this->SetFont($font1, '', 20);
        // $this->Cell(0, 0, $company->name, 0, 0, 'C');
        // $this->SetFont($font2, '', 6);
        // $this->Ln(4);
        // $this->Cell(60, 0, ""); $this->Cell(0, 0, REG_NO, 0, 0, 'C');
        // $this->SetFont($font2, '', 7);
        // $this->Ln(3);
        // $this->Cell(0, 0, $company->address1, 0, 0, 'C');
        // $this->Ln(3);
        // $this->Cell(0, 0, $company->address2, 0, 0, 'C');

        global $documentDate;

        $this->Ln(35);
        $headerY = $this->GetY();
        $headerStartX = $this->GetX();
        $this->SetFont($font2, '', 14);
        $documentText = $documentLabel . ' ' . $documentNo;
        $documentCellWidth = $this->GetStringWidth($documentText) + 2;
        $this->Cell($documentCellWidth, 6, $documentText, 'B');

        $paymentMethodX = $headerStartX + 20 + 2 + 50 + 50;
        $this->SetXY($paymentMethodX, $headerY);
        $this->Cell(30, 6, 'Date');
        $this->Cell(2, 6, ':');
        $this->Cell(50, 6, df($documentDate), 'B', 0, 'L');

        // $this->Ln(5);
        // $this->Cell(0, 0, $customer->name);
        // $this->Cell(0, 0, "Date: ".df2($object->date), 0, 0, 'R');
        
    }

    // Page footer
    function Footer()
    {
        $this->SetFont('','B', 20);
        $this->Ln(15);
        $this->Cell(0, 5, 'THANK YOU!');
        $this->SetFont('','B', 10);
        $this->Ln(7);        $this->Cell(0, 5, 'Call us @ +60 1122-440000');
        $this->Ln(5);        $this->Cell(0, 5, 'Email us @ apurewater02@gmail.com');

    }
    function LoadData($file)
    {
        $lines = file($file);
        $data = array();
        foreach($lines as $line){
            $data[] = explode(';',trim($line));
        }
        return $data;
    }
    function FancyTable()
    {
        
        global $invoiceIds, $paymentIds, $customerId, $outstandingBalance, $showOutstandingBalance, $statementTransactions;
        global $ref;
        $lineHeight = 89;
        $fillAlpha = .3;

        $customer = R::load("customer", $customerId);

        $company_name = $customer->company;
        $address = $customer->address . $customer->city;
        // $address = explode(PHP_EOL, $hotel->address);


        // $statement = R::LOAD("hotel_statement", $invoice->statement);
        // $hourly = $statement->hourly == 1;
        // $workers = R::find("hotel_statement_worker", "statement=?", [$invoice->statement]);

        // $this->Cell(0, 0, '', 'B');
        $this->Ln(1);
        $this->SetFont('','B', 9);
        $this->Cell(20, 6, 'Shop Name'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, $company_name); $this->Cell(50, 6, ''); $this->Cell(30, 6, 'Payment Method'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, 'Bank Transfer');
        $this->Ln(5);
        $this->Cell(20, 6, 'Area'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, $customer->city); $this->Cell(50, 6, ''); $this->Cell(30, 6, 'Bank'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, 'MayBank');
        $this->Ln(5);
        $this->Cell(20, 6, 'Name'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, $customer->contact); $this->Cell(50, 6, ''); $this->Cell(30, 6, 'Account Nmae'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, 'A PURE WATER SDN BHD');
        $this->Ln(5);
        $this->Cell(20, 6, 'Mobile No.'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, "+6$customer->mobile"); $this->Cell(50, 6, ''); $this->Cell(30, 6, 'Account Number'); $this->Cell(2, 6, ':'); $this->Cell(50, 6, '562311512009');

        
        $this->Ln(10);
        // $this->Cell(180, 6, 'Attention: '.$hotel->attn_to, '', '', 'C');
        $this->Ln(7);
        // $this->SetFont('','B', 9);
        // $this->Cell(180, 6, 'TAX INVOICE FOR '.date("d F, Y", strtotime($invoice->start_date)).' Until '.date("d F, Y", strtotime($invoice->end_date)), '', '', 'C');
        // $this->Ln(10);



        $cw = [12, 78, 28, 20, 27, 25]; //190
        $headers = ['No.', 'Item Description', 'Price', 'Qty', 'TOTAL RM', 'BALANCE RM'];

    //     $this->SetFont('','B', 9); $this->SetFillColor(235);

    //     //$this->Ln(.3);
        $left_margin = 10;
        foreach ($headers as $key => $value) {
            $this->cell($cw[$key], 5, $value, 1, 0, 'C');
            $left_margin += $cw[$key];
        }

    //     $items = R::find("invoice_item", "invoice=?", [$object->id]);
    //     $workers = R::find("worker", "id in(SELECT worker from invoice_worker where invoice=?)", [$object->id]);

    //     //var_dump($workers);
    //     $total = 0;

        $row_count = 10;// count($workers);
    //     $this->SetFont('','', 9); 
        $i = 0;

        $total_days = $total_salary = $total_hours = 0;
        $this->SetFont('','', 9);
        $runningBalance = $showOutstandingBalance ? (float) $outstandingBalance : 0;

        if ($showOutstandingBalance) {
            $this->SetFont('','B', 9);
            $this->Ln(5);
            $cell = 0;
            $this->Cell($cw[$cell++], 5, '', 1, 0, 'C');
            $this->Cell($cw[$cell] + $cw[$cell + 1] + $cw[$cell + 2] + $cw[$cell + 3], 5, 'PREVIOUS DUE', 1, 0, 'R');
            $cell += 4;
            $this->Cell($cw[$cell++], 5, nfz($runningBalance), 1, 0, 'R');
            $this->SetFont('','', 9);
        }

        $invoices = $invoiceIds
            ? R::find('invoice', 'customer_id=? AND id IN (' . implode(',', $invoiceIds) . ')', [$customerId])
            : [];
        $payments = $paymentIds
            ? R::find('collection', 'customer_id=? AND id IN (' . implode(',', $paymentIds) . ')', [$customerId])
            : [];
        $i = 1;
        $total = 0;
        foreach ($statementTransactions as $transaction) {
            if ($transaction['type'] === 'invoice') {
                if (!isset($invoices[$transaction['id']])) continue;
                $invoice = $invoices[$transaction['id']];
                $items = R::find('invoice_item', 'invoice_id=?', [$invoice->id]);

                foreach ($items as $item) {
                    $this->Ln(5);
                    $cell = 0;
                    $description = trim((string) $item->description);
                    if ($description === '' && (int) $item->product_variance_id > 0) {
                        $variance = R::load('product_variance', (int) $item->product_variance_id);
                        $description = trim((string) $variance->particulars);
                    }
                    $lineTotal = (float) $item->price * (float) $item->quantity;
                    $runningBalance += $lineTotal;
                    $this->Cell($cw[$cell++], 5, zerofill($i++,2), 1, 0, 'C');
                    $this->Cell($cw[$cell++], 5, $description, 1, 0);
                    $this->Cell($cw[$cell++], 5, nf($item->price), 1, 0, 'C');
                    $this->Cell($cw[$cell++], 5, $item->quantity, 1, 0, 'C');
                    $this->Cell($cw[$cell++], 5, nf($lineTotal), 1, 0, 'R');
                    $this->Cell($cw[$cell++], 5, nfz($runningBalance), 1, 0, 'R');
                    $total += $lineTotal;
                }
            } else {
                if (!isset($payments[$transaction['id']])) continue;
                $payment = $payments[$transaction['id']];
                $paymentAmount = (float) $payment->amount;
                $paymentDate = nn($payment->payment_date) ? $payment->payment_date : $payment->date;
                $descriptionParts = ['Payment'];
                if (nn($paymentDate)) $descriptionParts[] = df($paymentDate);
                if (nn($payment->payment_method)) $descriptionParts[] = $payment->payment_method;
                if (nn($payment->description)) $descriptionParts[] = $payment->description;
                $paymentDescription = implode(' - ', $descriptionParts);

                $this->Ln(5);
                $cell = 0;
                $this->Cell($cw[$cell++], 5, zerofill($i++,2), 1, 0, 'C');
                $this->Cell($cw[$cell] + $cw[$cell + 1] + $cw[$cell + 2], 5, $paymentDescription, 1, 0);
                $cell += 3;
                $this->Cell($cw[$cell++], 5, nf(0 - $paymentAmount), 1, 0, 'R');
                $runningBalance -= $paymentAmount;
                $this->Cell($cw[$cell++], 5, nfz($runningBalance), 1, 0, 'R');
                $total -= $paymentAmount;
            }
        }

        $this->SetFont('','B', 9);
        $this->Ln(5);
        $cell = 0;
        $this->Cell($cw[$cell++], 6, '', 1, 0);
        $this->Cell($cw[$cell] + $cw[$cell + 1] + $cw[$cell + 2] + $cw[$cell + 3], 6, 'CURRENT DUE', 1, 0, 'R');
        $cell += 4;
        $this->Cell($cw[$cell++], 6, nfz($runningBalance), 1, 0, 'R');

        

        /*if($hotel->commisson > 0){
            $this->Ln(6);
            $cell = 0;
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, 'SST @ 8%', 1, 0, 'R');
            $this->Cell($cw[$cell++], 6, nf($total_salary * .08), 1, 0, 'R');

            $this->Ln(6);
            $cell = 0;
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, 'NET TOTAL', 1, 0, 'R');
            $this->Cell($cw[$cell++], 6, nf($total_salary * 1.08), 1, 0, 'R');
        } 
        *//*
        if($hourly && $hotel->sst){
            $this->Ln(6);
            $cell = 0;
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, '', 1, 0);
            $this->Cell($cw[$cell++], 6, 'SST @ 8%', 1, 0, 'R');
            $this->Cell($cw[$cell++], 6, nf($total_salary * .08), 1, 0, 'R');
            $total_salary += $total_salary * .08;
        }

        $this->Ln(6);
        $cell = 0;
        $this->Cell($cw[$cell++], 6, '', 1, 0);
        $this->Cell($cw[$cell++], 6, '', 1, 0);
        $this->Cell($cw[$cell++], 6, '', 1, 0);
        $this->Cell($cw[$cell++], 6, 'NET TOTAL', 1, 0, 'R');
        $this->Cell($cw[$cell++], 6, nf($total_salary), 1, 0, 'R');



        $this->Ln(15);
        $this->SetFont('','B', 10);
        $this->Cell(110, 6, 'Payment Term 7 days upon receiving invoice');
        $this->Cell('', 6, 'Please issue cheque payable to:');
        $this->Ln(6);
        $this->Cell(120, ''); $this->Cell(0, 6, 'NEAT & CLEAN SERVICE SDN BHD');
        $this->Ln(5);
        $this->Cell(120, ''); $this->Cell(0, 6, 'Bank: RHB ISLAMIC BANK BERHAD');
        $this->Ln(5);
        $this->Cell(120, ''); $this->Cell(0, 6, 'Account No: 21439460011795');
        $this->Ln(5);
        $this->Cell(100, ''); $this->Cell(0, 6, 'OR', '', '', 'C');
        $this->Ln(5);
        $this->Cell(120, ''); $this->Cell(0, 6, 'Bank: MAYBANK BERHAD');
        $this->Ln(5);
        $this->Cell(120, ''); $this->Cell(0, 6, 'Account No: 562311326877');


        $this->Image("../../assets/nnc_sign.png", 10, $this->GetY() - 20, 70);

    //     $this->Ln(7);
    //     $lineHeight += 7;
    //     $left_margin = 10;
    //     $this->SetFont('','B', 9); 
    //     foreach ($headers as $key => $value) {
    //         $this->SetAlpha($fillAlpha); $this->Rect($left_margin, $lineHeight, $cw[$key] - 1, 6, 'F');
    //         $this->SetAlpha(1);
    //         if($key == 5){
    //             $this->cell($cw[$key], 0, "TOTAL");    
    //         } elseif($key == 6){
    //             $this->cell($cw[$key], 0, nf($total), 0, 0, 'R');    
    //         } else{
    //             $this->cell($cw[$key], 0, "");    
    //         }
    //         $left_margin += $cw[$key];
    //     }
*/
    }
}


class AlphaPDF extends PDF
{
    var $extgstates = array();

    // alpha: real value from 0 (transparent) to 1 (opaque)
    // bm:    blend mode, one of the following:
    //          Normal, Multiply, Screen, Overlay, Darken, Lighten, ColorDodge, ColorBurn,
    //          HardLight, SoftLight, Difference, Exclusion, Hue, Saturation, Color, Luminosity
    function SetAlpha($alpha, $bm='Normal')
    {
        // set alpha for stroking (CA) and non-stroking (ca) operations
        $gs = $this->AddExtGState(array('ca'=>$alpha, 'CA'=>$alpha, 'BM'=>'/'.$bm));
        $this->SetExtGState($gs);
    }

    function AddExtGState($parms)
    {
        $n = count($this->extgstates)+1;
        $this->extgstates[$n]['parms'] = $parms;
        return $n;
    }

    function SetExtGState($gs)
    {
        $this->_out(sprintf('/GS%d gs', $gs));
    }

    function _enddoc()
    {
        if(!empty($this->extgstates) && $this->PDFVersion<'1.4')
            $this->PDFVersion='1.4';
        parent::_enddoc();
    }

    function _putextgstates()
    {
        for ($i = 1; $i <= count($this->extgstates); $i++)
        {
            $this->_newobj();
            $this->extgstates[$i]['n'] = $this->n;
            $this->_out('<</Type /ExtGState');
            $parms = $this->extgstates[$i]['parms'];
            $this->_out(sprintf('/ca %.3F', $parms['ca']));
            $this->_out(sprintf('/CA %.3F', $parms['CA']));
            $this->_out('/BM '.$parms['BM']);
            $this->_out('>>');
            $this->_out('endobj');
        }
    }

    function _putresourcedict()
    {
        parent::_putresourcedict();
        $this->_out('/ExtGState <<');
        foreach($this->extgstates as $k=>$extgstate)
            $this->_out('/GS'.$k.' '.$extgstate['n'].' 0 R');
        $this->_out('>>');
    }

    function _putresources()
    {
        $this->_putextgstates();
        parent::_putresources();
    }
}

$pdf = new AlphaPDF();
$pdf->SetFont($font2,'',9);
$pdf->AddPage('P', 'A4');
$pdf->Ln(2);

$pdf->Ln(5);
$pdf->SetFont($font2,'',8);
$pdf->FancyTable();

$pdf->Ln(15);
$pdf->SetFont($font2,'',8);
$pdf->Cell(140, 0, "");
// $pdf->Cell(0, 6, "Issued by: ".username($object->entry_by), 'T', 0, 'R');

// $pdf->Output('I', COMPANY."$ref.pdf");
$pdfPath = __DIR__ . "/docs/$ref.pdf";
$pdf->Output($pdfPath, 'F');
try {
    $generatedFiles = convertPdfToImages($pdfPath, $ref);
    @unlink($pdfPath);
} catch (Throwable $error) {
    error_log('Store invoice image conversion failed: ' . $error->getMessage());
    sendStorePdfFallback($pdfPath);
}
$imagePath = __DIR__ . '/docs/' . $ref . '.jpg';
if (!is_file($imagePath) && $generatedFiles && is_file($generatedFiles[0])) {
    if (!copy($generatedFiles[0], $imagePath)) {
        throw new Exception("Could not prepare the invoice image: $imagePath");
    }
}
if (!is_file($imagePath)) {
    throw new Exception("Invoice image was not generated: $imagePath");
}

$scriptPath = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/store/app/pages/view/exportables/invoice.php';
$imageUrl = rtrim(dirname($scriptPath), '/') . '/docs/' . rawurlencode($ref) . '.jpg';
$imageUrlHtml = htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8');
  $imageUrlJson = json_encode($imageUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
  $fileName = $ref . '.jpg';
  $fileNameHtml = htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8');
  $fileNameJson = json_encode($fileName, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
header('Content-Type: text/html; charset=utf-8');
echo <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Invoice</title>
  <noscript><meta http-equiv="refresh" content="0;url=$imageUrlHtml"></noscript>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; background: #eef1f4; color: #222; font: 16px Arial, sans-serif; }
    .share-toolbar { position: sticky; top: 0; z-index: 1; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 10px; padding: 10px 14px; background: #fff; box-shadow: 0 1px 5px rgba(0, 0, 0, .14); }
    .share-toolbar button, .share-toolbar a { min-height: 42px; padding: 0 14px; border: 0; border-radius: 6px; background: #1467d2; color: #fff; font: inherit; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; }
    #download-image { background: #515b66; }
    #share-status { flex: 1 1 100%; color: #555; font-size: 13px; }
    main { padding: 12px; }
    #invoice-image { display: block; width: 100%; max-width: 1100px; height: auto; margin: 0 auto; background: #fff; }
    @media (min-width: 769px) { .share-toolbar { display: none; } body.mobile-share .share-toolbar { display: flex; } main { padding: 0; } }
  </style>
</head>
<body>
  <div class="share-toolbar">
    <span id="share-status" role="status" aria-live="polite"></span>
    <button id="share-image" type="button">Share image</button>
    <button id="copy-image" type="button">Copy image</button>
    <a id="download-image" href="$imageUrlHtml" download="$fileNameHtml" target="_blank" rel="noopener">Download image</a>
  </div>
  <main><img id="invoice-image" src="$imageUrlHtml" alt="Invoice"></main>
  <script>
    const imageUrl = $imageUrlJson;
    const fileName = $fileNameJson;
    const shareButton = document.getElementById('share-image');
    const copyButton = document.getElementById('copy-image');
    const status = document.getElementById('share-status');
    const isMobile = window.matchMedia('(max-width: 768px)').matches
      || /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent)
      || navigator.maxTouchPoints > 1;
    let imageFile = null;
    let clipboardImage = null;

    function prepareClipboardImage() {
      const image = document.getElementById('invoice-image');
      return new Promise(function (resolve, reject) {
        function drawImageToCanvas() {
          try {
            if (!image.naturalWidth || !image.naturalHeight) {
              throw new Error('Invoice image is not ready.');
            }
            const canvas = document.createElement('canvas');
            canvas.width = image.naturalWidth;
            canvas.height = image.naturalHeight;
            const context = canvas.getContext('2d');
            if (!context) throw new Error('Canvas is unavailable.');
            context.drawImage(image, 0, 0);
            canvas.toBlob(function (blob) {
              if (blob) resolve(blob);
              else reject(new Error('Could not prepare the clipboard image.'));
            }, 'image/png');
          } catch (error) {
            reject(error);
          }
        }

        if (image.complete) {
          drawImageToCanvas();
        } else {
          image.addEventListener('load', drawImageToCanvas, { once: true });
          image.addEventListener('error', function () {
            reject(new Error('Invoice image could not be loaded.'));
          }, { once: true });
        }
      });
    }

    if (!isMobile) {
      window.location.replace(imageUrl);
    } else {
      document.body.classList.add('mobile-share');
      if (!window.isSecureContext) {
        status.textContent = 'Direct sharing requires HTTPS. Download the image to share it from your files app.';
      } else {
        status.textContent = 'Preparing image...';
      }

      fetch(imageUrl, { cache: 'no-store' })
        .then(function (response) {
          if (!response.ok) throw new Error('Image could not be loaded.');
          return response.blob();
        })
        .then(function (blob) {
          imageFile = new File([blob], fileName, { type: blob.type || 'image/jpeg' });
          if (window.isSecureContext && navigator.clipboard && navigator.clipboard.write && window.ClipboardItem) {
            return prepareClipboardImage().then(function (clipboardBlob) {
              clipboardImage = clipboardBlob;
              status.textContent = 'Image ready to share or copy.';
            });
          }
          status.textContent = window.isSecureContext
            ? 'Image ready. Clipboard image copy is not supported in this browser.'
            : 'Direct sharing and clipboard copy require HTTPS. Use Download image for now.';
        })
        .catch(function () {
          status.textContent = 'Image sharing is unavailable. Use Download instead.';
        });

      copyButton.addEventListener('click', async function () {
        if (!window.isSecureContext || !navigator.clipboard || !navigator.clipboard.write || !window.ClipboardItem) {
          status.textContent = 'Copying an image requires HTTPS and clipboard image support.';
          return;
        }
        if (!clipboardImage) {
          status.textContent = 'The image is still preparing. Try again in a moment.';
          return;
        }
        try {
          await navigator.clipboard.write([new ClipboardItem({ 'image/png': clipboardImage })]);
          status.textContent = 'Image copied. Paste it into WhatsApp.';
        } catch (error) {
          status.textContent = 'Could not copy the image. Use Download image instead.';
        }
      });

      shareButton.addEventListener('click', async function () {
        let canShareFile = false;
        try {
          canShareFile = Boolean(
            window.isSecureContext
            && imageFile
            && navigator.share
            && navigator.canShare
            && navigator.canShare({ files: [imageFile] })
          );
        } catch (error) {
          canShareFile = false;
        }

        if (!canShareFile) {
          status.textContent = window.isSecureContext
            ? 'Direct file sharing is not supported here. Use Download image instead.'
            : 'Direct sharing requires HTTPS. Use Download image to share it from your files app.';
          return;
        }

        try {
          await navigator.share({ files: [imageFile] });
        } catch (error) {
          if (error.name !== 'AbortError') {
            status.textContent = 'The image could not be shared.';
          }
        }
      });
    }
  </script>
</body>
</html>
HTML;


function resolveStorePdfToPpm()
{
    $programFiles = getenv('ProgramFiles');
    $programFilesX86 = getenv('ProgramFiles(x86)');
    $candidates = [
        getenv('PDFTOPPM_PATH'),
        '/usr/bin/pdftoppm',
        '/usr/local/bin/pdftoppm',
        '/opt/homebrew/bin/pdftoppm',
        'C:\\poppler\\Library\\bin\\pdftoppm.exe',
    ];
    if ($programFiles) {
        $candidates[] = $programFiles . '\\poppler\\Library\\bin\\pdftoppm.exe';
    }
    if ($programFilesX86) {
        $candidates[] = $programFilesX86 . '\\poppler\\Library\\bin\\pdftoppm.exe';
    }
    foreach ([$programFiles, $programFilesX86, 'C:/tools'] as $searchRoot) {
        if (!$searchRoot) continue;
        $pattern = rtrim(str_replace('\\', '/', $searchRoot), '/') . '/poppler*/Library/bin/pdftoppm.exe';
        foreach ((array) glob($pattern) as $match) {
            $candidates[] = $match;
        }
    }

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate, " \t\n\r\0\x0B\"");
        if ($candidate !== '' && is_file($candidate)) {
            return $candidate;
        }
    }

    if (function_exists('shell_exec')) {
        $lookupCommand = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN'
            ? 'where pdftoppm 2>NUL'
            : 'command -v pdftoppm 2>/dev/null';
        $located = shell_exec($lookupCommand);
        foreach (preg_split('/\r\n|\r|\n/', (string) $located) as $candidate) {
            $candidate = trim($candidate, " \t\n\r\0\x0B\"");
            if ($candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
    }

    return '';
}

function convertPdfToImages($pdfPath, $outputName)
{
    if (!function_exists('shell_exec')) {
        throw new Exception('shell_exec is disabled; Poppler cannot convert this PDF to an image.');
    }
    if (!is_file($pdfPath)) {
        throw new Exception("PDF file not found: $pdfPath");
    }
    $pdftoppm = resolveStorePdfToPpm();
    if ($pdftoppm === '') {
        throw new Exception('Poppler was not found. Set PDFTOPPM_PATH or add pdftoppm to PATH.');
    }

    $docsDir = __DIR__ . '/docs';
    if (!is_dir($docsDir) || !is_writable($docsDir)) {
        throw new Exception("Invoice image directory is not writable: $docsDir");
    }
    $outputBase = $docsDir . '/' . $outputName . '-tmp-' . str_replace('.', '', uniqid('', true));
    $command = escapeshellarg($pdftoppm) . ' -jpeg '
        . escapeshellarg($pdfPath) . ' '
        . escapeshellarg($outputBase) . ' 2>&1';
    $output = shell_exec($command);
    $generatedFiles = glob($outputBase . '-*.jpg');
    if (!$generatedFiles) {
        throw new Exception('PDF-to-image conversion failed: ' . trim((string) $output));
    }
    natsort($generatedFiles);
    $generatedFiles = array_values($generatedFiles);

    $imageFiles = [];
    foreach ($generatedFiles as $index => $generatedFile) {
        $suffix = $index === 0 ? '' : '-' . ($index + 1);
        $imagePath = $docsDir . '/' . $outputName . $suffix . '.jpg';
        if (!copy($generatedFile, $imagePath)) {
            throw new Exception("Could not write invoice image: $imagePath");
        }
        @unlink($generatedFile);
        $imageFiles[] = $imagePath;
    }
    return $imageFiles;
}

function sendStorePdfFallback($pdfPath)
{
    if (!is_file($pdfPath)) {
        http_response_code(500);
        exit('Invoice image conversion failed and no PDF fallback is available.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($pdfPath) . '"');
    header('Content-Length: ' . filesize($pdfPath));
    readfile($pdfPath);
    exit;
}

?>
