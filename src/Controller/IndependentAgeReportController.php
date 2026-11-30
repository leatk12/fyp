<?php

namespace App\Controller;

use App\Service\IndependentAgeReportService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class IndependentAgeReportController extends AbstractController
{
    #[Route(
        '/independent-age/reports',
        name: 'app_independent_age_report',
        methods: ['GET']
    )]
    public function index(
        Request $request,
        IndependentAgeReportService $service
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $timezone = new \DateTimeZone('Europe/London');

        $today = new \DateTimeImmutable('today', $timezone);

        $startText = $request->query->getString(
            'start',
            $today->modify('first day of this month')->format('Y-m-d')
        );

        $endText = $request->query->getString(
            'end',
            $today->format('Y-m-d')
        );

        $start = $this->parseDate($startText);
        $end = $this->parseDate($endText);

        $errors = [];

        if ($start === null) {
            $errors[] = 'Enter a valid start date.';
        }

        if ($end === null) {
            $errors[] = 'Enter a valid end date.';
        }

        if (
            $start !== null
            && $end !== null
            && $end < $start
        ) {
            $errors[] = 'End date must be on or after start date.';
        }

        $report = $errors === []
            ? $service->generate($start, $end)
            : null;

        return $this->render(
            'independent_age/report.html.twig',
            [
                'startText' => $startText,
                'endText' => $endText,
                'start' => $start,
                'end' => $end,
                'errors' => $errors,
                'report' => $report,
                'generatedAt' => new \DateTimeImmutable(
                    'now',
                    $timezone
                ),
            ],
            new Response(
                '',
                $errors === []
                    ? Response::HTTP_OK
                    : Response::HTTP_BAD_REQUEST
            )
        );
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        if (
            !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
            || (int) substr($value, 0, 4) < 1000
        ) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value,
            new \DateTimeZone('Europe/London')
        );

        $errors = \DateTimeImmutable::getLastErrors();

        if (
            $date === false
            || (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            )
        ) {
            return null;
        }

        return $date->format('Y-m-d') === $value
            ? $date
            : null;
    }
}