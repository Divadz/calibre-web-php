<?php

declare(strict_types=1);

namespace App\Controller\Edit;

use App\Auth\AuthContext;
use App\Auth\Role;
use App\Catalog\Book;
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CatalogFilter;
use App\Catalog\CustomColumnRepository;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Upload\BookFormValues;
use App\Upload\BookMetadataForm;
use App\Upload\MetadataExtractorRegistry;
use App\Upload\UploadValidator;
use Twig\Environment;

/**
 * Upload de nouveaux livres, édition des métadonnées standard et suppression (cahier des charges
 * §5.6, périmètre MVP du Lot 4). Frontière impure fine : lit $_FILES/POST et délègue toute la
 * logique aux composants testés ({@see UploadValidator}, {@see MetadataExtractorRegistry},
 * {@see BookMetadataForm}, {@see CalibreWriter}).
 */
final class EditBookController
{
    public function __construct(
        private readonly CalibreRepository $books,
        private readonly CalibreWriter $writer,
        private readonly MetadataExtractorRegistry $extractors,
        private readonly UploadValidator $validator,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
        private readonly ?CustomColumnRepository $customColumns = null,
    ) {
    }

    public function uploadForm(): Response
    {
        $this->authContext->requireRole(Role::Upload);

        return Response::html($this->twig->render('edit/upload.twig', [
            'error' => null,
            'accept' => $this->validator->allowedExtensions(),
        ]));
    }

    public function upload(): Response
    {
        $this->authContext->requireRole(Role::Upload);

        $file = $this->request->files['book'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->uploadError('Aucun fichier reçu, ou fichier trop volumineux (voir les limites du serveur).');
        }

        $tmpPath = (string) $file['tmp_name'];
        // Garde-fou : n'accepter qu'un vrai fichier issu d'un upload HTTP (évite l'inclusion de
        // fichiers locaux via un tmp_name forgé).
        if (!is_uploaded_file($tmpPath)) {
            throw HttpException::forbidden('Upload invalide.');
        }

        $validation = $this->validator->validate($tmpPath, (string) $file['name']);
        if ($validation['error'] !== null) {
            return $this->uploadError($validation['error']);
        }

        $fallbackTitle = pathinfo((string) $file['name'], PATHINFO_FILENAME);
        $extracted = $this->extractors->extract($tmpPath, $validation['extension'], $fallbackTitle);
        $bookId = $this->writer->create($extracted->metadata, $tmpPath, $validation['extension'], $extracted->coverData);

        // On atterrit sur l'édition pour laisser l'utilisateur relire/compléter les métadonnées.
        return Response::redirect("/book/{$bookId}/edit?created=1");
    }

    public function editForm(string $id): Response
    {
        $user = $this->authContext->requireRole(Role::Edit);
        $book = $this->requireBook($id, $user);

        return Response::html($this->twig->render('edit/metadata.twig', [
            'book' => $book,
            'values' => BookFormValues::fromBook($book),
            'created' => ($this->request->query['created'] ?? null) === '1',
            'error' => null,
            'imported' => false,
            'customColumns' => $this->customColumnValues($book->id),
        ]));
    }

    public function update(string $id): Response
    {
        $user = $this->authContext->requireRole(Role::Edit);
        $book = $this->requireBook($id, $user);

        $this->writer->updateMetadata($book->id, BookMetadataForm::fromPost($this->request->post));
        $this->syncCustomColumns($book->id);

        return Response::redirect("/book/{$book->id}");
    }

    /**
     * Valeurs actuelles des colonnes perso « étagère » pour le pré-remplissage du formulaire.
     *
     * @return list<array{column: \App\Catalog\CustomColumn, value: string}>
     */
    private function customColumnValues(int $bookId): array
    {
        if ($this->customColumns === null) {
            return [];
        }

        $out = [];
        foreach ($this->customColumns->supportedColumns() as $column) {
            $out[] = ['column' => $column, 'value' => implode(', ', $this->customColumns->valuesForBook($column, $bookId))];
        }

        return $out;
    }

    /**
     * Applique les colonnes perso soumises. On ne synchronise QUE les colonnes réellement présentes
     * dans le POST : un formulaire qui ne les affiche pas (ex. après import externe) ne les efface pas.
     */
    private function syncCustomColumns(int $bookId): void
    {
        if ($this->customColumns === null) {
            return;
        }

        foreach ($this->customColumns->supportedColumns() as $column) {
            $field = $column->formField();
            if (!array_key_exists($field, $this->request->post)) {
                continue;
            }
            $values = array_map(trim(...), explode(',', (string) $this->request->post[$field]));
            $this->writer->syncCustomColumnValues($column, $bookId, $values);
        }
    }

    public function delete(string $id): Response
    {
        $user = $this->authContext->requireRole(Role::Delete);
        $book = $this->requireBook($id, $user);

        $this->writer->delete($book->id);

        return Response::redirect('/');
    }

    private function requireBook(string $id, \App\Auth\User $user): Book
    {
        $book = $this->books->findById((int) $id, CatalogFilter::forUser($user));
        if ($book === null) {
            throw HttpException::notFound('Livre introuvable.');
        }

        return $book;
    }

    private function uploadError(string $message): Response
    {
        return Response::html($this->twig->render('edit/upload.twig', [
            'error' => $message,
            'accept' => $this->validator->allowedExtensions(),
        ]), 422);
    }
}
