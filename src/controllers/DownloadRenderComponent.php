<?php
/**
 * DownloadRenderComponent.php
 *
 * @package controllerframework\controllers
 * @version 1.0
 * @copyright (c) 2025, Dirk Van Meirvenne
 * @author Dirk Van Meirvenne <van.meirvenne.dirk at gmail.com>
 */
namespace controllerframework\controllers;

use controllerframework\registry\Request;

/**
 * Renders a xls file download to the browser
 *
 * @link ../graphs/controllers%20(Application%20Controller)%20Class%20Diagram.svg Controllers class diagram
 * @author Dirk Van Meirvenne <van.meirvenne.dirk at gmail.com>
 */
class DownloadRenderComponent extends DatarequestRenderComponent {
    
    /**
     * Renders xls download to the browser
     * 
     * @param Request $request Request must contain filename, columnNames, and results
     */
    #[\Override]
    public function render(Request $request): void {
        header('Content-Type: text/csv');
        $filename = (string) ($request->get('filename') ?? 'download.csv');
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[\x00-\x1F\x7F]/', '', $filename) ?? '';
        if ($filename === '') {
            $filename = 'download.csv';
        }
        $fallbackFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'download.csv';
        header(
            'Content-Disposition: attachment; filename="' . $fallbackFilename . '"; filename*=UTF-8\'\'' . rawurlencode($filename)
        );
        header('Pragma: no-cache');
        header("Expires: 0");

        $outstream = fopen("php://output", "w");
        $line = ($request->get('columnNames') . PHP_EOL);
        fwrite($outstream, $line);

        foreach ($request->get('results') as $line) {
            fputcsv($outstream, $line, ";");
        }
        fclose($outstream);
        exit();        
    }
}
