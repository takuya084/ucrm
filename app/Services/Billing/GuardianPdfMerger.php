<?php

namespace App\Services\Billing;

/** Imports local, application-generated PDF pages without rendering all HTML at once. */
final class GuardianPdfMerger
{
    public function merge(array $paths, string $destination): int
    {
        require_once base_path('third_party/pdf/fpdf/fpdf.php');
        require_once base_path('third_party/pdf/fpdi/src/autoload.php');
        $pdf = new \setasign\Fpdi\Fpdi();
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle('Guardian documents');
        $count = 0;
        try {
            foreach ($paths as $path) {
                $pages = $pdf->setSourceFile($path);
                for ($page = 1; $page <= $pages; $page++) {
                    $template = $pdf->importPage($page);
                    $size = $pdf->getTemplateSize($template);
                    $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $pdf->useImportedPage($template, 0, 0, $size['width'], $size['height']);
                    $count++;
                }
            }
            if (!$count) throw new \RuntimeException('No printable PDF pages.');
            $pdf->Output('F', $destination);
            chmod($destination, 0600);
        } finally {
            $pdf->cleanUp(true);
        }
        return $count;
    }
}
