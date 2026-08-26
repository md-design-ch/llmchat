<?php
namespace App\Controller;

use App\Entity\Document;
use App\Entity\User;
use App\Message\IngestDocument;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

class DocumentController extends AbstractController
{
    #[Route('/chat/library', name: 'library_index', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        $documents = $em->getRepository(Document::class)->findBy(['owner' => $this->getUser()], ['createdAt' => 'DESC']);
        $hasPending = array_any($documents, static fn (Document $document): bool => in_array($document->getStatus(), ['queued', 'processing'], true));

        return $this->render('library/index.html.twig', ['documents' => $documents, 'has_pending' => $hasPending]);
    }
    #[Route('/chat/library/upload', name: 'library_upload', methods: ['POST'])]
    public function upload(Request $request, EntityManagerInterface $em, MessageBusInterface $bus, string $uploadDir): Response
    {
        if (!$this->isCsrfTokenValid('upload-pdf', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
        $file = $request->files->get('pdf');
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > 100 * 1024 * 1024 || $file->getMimeType() !== 'application/pdf') { $this->addFlash('error', 'Choose a valid PDF up to 100 MB.'); return $this->redirectToRoute('library_index'); }
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0770, true) && !is_dir($uploadDir)) throw new \RuntimeException('Cannot create upload directory.');
        $stored = bin2hex(random_bytes(20)).'.pdf'; $file->move($uploadDir, $stored);
        /** @var User $user */ $user = $this->getUser(); $document = new Document($user, $file->getClientOriginalName(), $stored);
        $name = trim((string) $request->request->get('name'));
        if ($name !== '') {
            $document->setDisplayName(mb_substr($name, 0, 120));
        }
        $em->persist($document); $em->flush();
        try {
            $bus->dispatch(new IngestDocument((int) $document->getId()));
            $this->addFlash('success', 'Book uploaded and queued for background processing.');
        } catch (\Throwable $e) {
            $document->setStatus('failed')->setError(mb_substr($e->getMessage(), 0, 2000));
            $em->flush();
            $this->addFlash('error', 'The book was saved, but it could not be queued.');
        }

        return $this->redirectToRoute('library_index');
    }

    #[Route('/chat/library/{id}/name', name: 'library_rename', methods: ['POST'])]
    public function rename(Document $document, Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if ($document->getOwner()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('rename-document-'.$document->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $name = trim((string) $request->request->get('name'));
        $document->setDisplayName($name === '' ? null : mb_substr($name, 0, 120));
        $em->flush();
        $this->addFlash('success', $name === '' ? 'Name cleared.' : sprintf('Book renamed to “%s”.', $document->getDisplayName()));

        return $this->redirectToRoute('library_index');
    }

    #[Route('/chat/library/{id}/delete', name: 'library_delete', methods: ['POST'])]
    public function delete(Document $document, Request $request, EntityManagerInterface $em, string $uploadDir): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if ($document->getOwner()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('delete-document-'.$document->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $storedName = $document->getStoredName();
        $em->remove($document);
        $em->flush();

        $fileRemoved = preg_match('/^[a-f0-9]{40}\.pdf$/D', $storedName) === 1;
        $path = rtrim($uploadDir, '/').'/'.$storedName;
        if ($fileRemoved && is_file($path)) {
            $fileRemoved = unlink($path);
        }

        if ($fileRemoved) {
            $this->addFlash('success', 'Book, extracted chunks and uploaded PDF deleted.');
        } else {
            $this->addFlash('error', 'Book and extracted chunks deleted, but the uploaded PDF could not be removed from storage.');
        }

        return $this->redirectToRoute('library_index');
    }
}
