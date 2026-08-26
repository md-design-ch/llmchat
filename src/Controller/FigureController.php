<?php
namespace App\Controller;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

class FigureController extends AbstractController
{
    #[Route('/chat/library/{id}/cover', name: 'library_cover', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function cover(int $id, Connection $connection): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $row = $connection->fetchAssociative(
            'SELECT cover, cover_mime FROM document WHERE id = :id AND owner_id = :user AND cover IS NOT NULL',
            ['id' => $id, 'user' => $user->getId()]
        );
        if ($row === false) {
            throw $this->createNotFoundException();
        }

        return $this->binary($row['cover'], (string) $row['cover_mime']);
    }

    #[Route('/chat/figures/{id}', name: 'chat_figure', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function show(int $id, Connection $connection): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $figure = $connection->fetchAssociative(
            'SELECT i.mime, i.data, i.caption FROM document_image i '
            .'INNER JOIN document d ON d.id = i.document_id '
            .'WHERE i.id = :id AND i.user_id = :user AND d.owner_id = :user',
            ['id' => $id, 'user' => $user->getId()]
        );
        if ($figure === false) {
            throw $this->createNotFoundException();
        }

        return $this->binary($figure['data'], (string) $figure['mime']);
    }

    private function binary(mixed $raw, string $mime): Response
    {
        $data = is_resource($raw) ? (string) stream_get_contents($raw) : (string) $raw;

        $response = new Response($data, Response::HTTP_OK, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($data),
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }
}
