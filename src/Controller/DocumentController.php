<?php
namespace App\Controller;

use App\Entity\Document;
use App\Entity\User;
use App\Service\RagClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DocumentController extends AbstractController
{
    #[Route('/chat/library', name: 'library_index', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        return $this->render('library/index.html.twig', ['documents' => $em->getRepository(Document::class)->findBy(['owner' => $this->getUser()], ['createdAt' => 'DESC'])]);
    }
    #[Route('/chat/library/upload', name: 'library_upload', methods: ['POST'])]
    public function upload(Request $request, EntityManagerInterface $em, RagClient $rag, string $uploadDir): Response
    {
        if (!$this->isCsrfTokenValid('upload-pdf', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
        $file = $request->files->get('pdf');
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > 100 * 1024 * 1024 || $file->getMimeType() !== 'application/pdf') { $this->addFlash('error', 'Choose a valid PDF up to 100 MB.'); return $this->redirectToRoute('library_index'); }
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0770, true) && !is_dir($uploadDir)) throw new \RuntimeException('Cannot create upload directory.');
        $stored = bin2hex(random_bytes(20)).'.pdf'; $file->move($uploadDir, $stored);
        /** @var User $user */ $user = $this->getUser(); $document = new Document($user, $file->getClientOriginalName(), $stored);
        $em->persist($document); $em->flush();
        try { $document->setStatus('processing'); $em->flush(); $rag->ingest($document, rtrim($uploadDir, '/').'/'.$stored); $document->setStatus('ready'); $this->addFlash('success', 'Book processed and added to your library.'); }
        catch (\Throwable $e) { $document->setStatus('failed')->setError(mb_substr($e->getMessage(), 0, 2000)); $this->addFlash('error', 'Upload saved, but processing failed. Check the RAG worker.'); }
        $em->flush(); return $this->redirectToRoute('library_index');
    }
}
