<?php

declare(strict_types=1);

use App\Ledger\OpeningBalance;
use App\Models\BankStatement;
use App\Services\Bank\BankImporter;
use Illuminate\Http\UploadedFile;

/*
| Bank fixtures (Phase 15, D176–D180): statements in the layouts Indian banks export. The figures
| are made up; the column names follow each bank's CSV download. [VERIFY] against real samples.
*/

/** An HDFC statement for October 2026 with its preamble, opening at ₹4,00,000. */
function hdfcCsv(): string
{
    return implode("\n", [
        'HDFC BANK Ltd.,,,,,,',
        'Account No : 50200012345678,,,,,,',
        'Statement From : 01/10/2026 To : 31/10/2026,,,,,,',
        ',,,,,,',
        'Date,Narration,Chq./Ref.No.,Value Dt,Withdrawal Amt.,Deposit Amt.,Closing Balance',
        '01/10/26,NEFT CR-NORTHWIND ANALYTICS,N261001123,01/10/26,,"1,18,000.00","5,18,000.00"',
        '05/10/26,POS 4512XXXX AWS EMEA,000000000000,05/10/26,"8,450.00",,"5,09,550.00"',
        '12/10/26,IMPS-RENT OCT-COWORK HUB,IMPS261012,12/10/26,"22,000.00",,"4,87,550.00"',
        '31/10/26,CHRG: SMS ALERTS,,31/10/26,17.70,,"4,87,532.30"',
        ',,,,,,',
        '*** End of statement ***,,,,,,',
    ]);
}

function iciciCsv(): string
{
    return implode("\n", [
        'DETAILED STATEMENT',
        'S No.,Value Date,Transaction Date,Cheque Number,Transaction Remarks,Withdrawal Amount (INR ),Deposit Amount (INR ),Balance (INR )',
        '1,02/10/2026,02/10/2026,-,UPI/261002/RHEA KAPOOR,0.00,"29,500.00","1,29,500.00"',
        '2,07/10/2026,07/10/2026,-,BIL/GITHUB INC,"1,650.00",0.00,"1,27,850.00"',
    ]);
}

function axisCsv(): string
{
    return implode("\n", [
        'Tran Date,CHQNO,PARTICULARS,DR,CR,BAL,SOL',
        '03-10-2026,,NEFT/KIRAN EXPORTS,,"80,000.00","2,80,000.00",1234',
        '09-10-2026,,ECS/LIC PREMIUM,"5,000.00",,"2,75,000.00",1234',
    ]);
}

function kotakCsv(): string
{
    return implode("\n", [
        'Sl. No.,Transaction Date,Value Date,Description,Chq / Ref No.,Amount,Dr / Cr,Balance,Dr / Cr',
        '1,04-10-2026,04-10-2026,UPI-SWIGGY,UPI4321,450.00,DR,"9,550.00",CR',
        '2,06-10-2026,06-10-2026,NEFT-ACME INC,N9988,"2,000.00",CR,"11,550.00",CR',
    ]);
}

function sbiCsv(): string
{
    return implode("\n", [
        'Txn Date,Value Date,Description,Ref No./Cheque No.,Debit,Credit,Balance',
        '1 Oct 2026,1 Oct 2026,BY TRANSFER-NEFT ASHA RETAIL,TRF123, ,"50,000.00","1,50,000.00"',
        '8 Oct 2026,8 Oct 2026,TO TRANSFER-GST PAYMENT,TRF456,"18,000.00", ,"1,32,000.00"',
    ]);
}

function statementUpload(string $content, string $name = 'statement.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

/** Books opening at ₹4,00,000 on 1 April 2026, as the HDFC statement does before October. */
function bankBooks(): object
{
    $books = invoicingBooks();
    $books->company->update(['opening_balance_paise' => 4_00_000_00]);
    app(OpeningBalance::class)->post($books->company->fresh(), fyDay());

    return $books;
}

/** Uploads and imports a statement into the company account. */
function importStatement(object $books, string $content, string $name = 'statement.csv'): BankStatement
{
    $importer = app(BankImporter::class);
    $statement = $importer->upload($books->company, $books->account, statementUpload($content, $name), $books->admin);

    return $importer->import($statement, $importer->layout($statement) ?? throw new LogicException('layout'), $books->admin);
}
