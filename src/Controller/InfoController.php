<?php

namespace App\Controller;

use App\Account\DolibearCaptcha;
use App\Entity\ContactMessage;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The general pages of the tool (RM4138): what it is for, about, legal notice, privacy, and the contact
 * form — its messages mailed to the team and kept for the administration.
 */
final class InfoController extends AbstractController
{
    #[Route('/a-quoi-sert', name: 'info_purpose')]
    public function purpose(): Response
    {
        return $this->render('info/purpose.html.twig');
    }

    /** The Dolibarr module MMI DoliMods: what it does, how to install it, how to add this catalogue as its repository (RM4299). */
    #[Route('/module-dolimods', name: 'info_dolimods')]
    public function dolimods(
        \App\Account\AppSettings $settings,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(default:default_public_url:DOLIMODS_PUBLIC_URL)%')] string $publicUrl = '',
    ): Response {
        $index = '' === $publicUrl
            ? $this->generateUrl('repo_index', [], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL)
            : rtrim($publicUrl, '/').$this->generateUrl('repo_index');

        return $this->render('info/dolimods.html.twig', ['index_open' => (bool) $settings->get('dolimods_index_public'), 'index_url' => $index]);
    }

    #[Route('/a-propos', name: 'info_about')]
    public function about(): Response
    {
        return $this->render('info/about.html.twig');
    }

    #[Route('/mentions-legales', name: 'info_legal')]
    public function legal(): Response
    {
        return $this->render('info/legal.html.twig');
    }

    #[Route('/confidentialite', name: 'info_privacy')]
    public function privacy(): Response
    {
        return $this->render('info/privacy.html.twig');
    }

    #[Route('/contact', name: 'info_contact', methods: ['GET', 'POST'])]
    public function contact(
        Request $request,
        EntityManagerInterface $em,
        MailerInterface $mailer,
        DolibearCaptcha $captcha,
        LoggerInterface $logger,
        #[Autowire(service: 'limiter.contact')] RateLimiterFactoryInterface $limiter,
        #[Autowire('%env(MAILER_FROM)%')] string $from,
        #[Autowire('%env(default::CONTACT_TO)%')] string $to,
    ): Response {
        $user = $this->getUser() instanceof User ? $this->getUser() : null;
        $data = ['name' => $user?->getDisplayName() ?? '', 'email' => $user?->getEmail() ?? '', 'subject' => $request->query->getString('sujet', 'question'), 'about' => $request->query->getString('a_propos'), 'message' => ''];
        $errors = [];
        if ($request->isMethod('POST')) {
            foreach (array_keys($data) as $k) {
                $data[$k] = trim($request->request->getString($k));
            }
            if (!$this->isCsrfTokenValid('contact', $request->request->getString('_token'))) {
                $errors[] = 'Formulaire expiré, recommence.';
            }
            if ('' !== $request->request->getString('website')) {
                return $this->redirectToRoute('info_contact_sent'); // honeypot: a robot filled the hidden field
            }
            if ('' === $data['name'] || mb_strlen($data['name']) > 100) {
                $errors[] = 'Ton nom (100 caractères au plus).';
            }
            if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($data['email']) > 180) {
                $errors[] = 'Une adresse e-mail valide, pour te répondre.';
            }
            if (!isset(ContactMessage::SUBJECTS[$data['subject']])) {
                $errors[] = 'Choisis un sujet.';
            }
            if (mb_strlen($data['message']) < 10 || mb_strlen($data['message']) > 10000) {
                $errors[] = 'Ton message (de 10 à 10 000 caractères).';
            }
            if (null === $user && !$captcha->verify($request->getSession(), $request->request->getString('captcha'))) {
                $errors[] = 'La réponse à la question de Dolibear n\'est pas la bonne.';
            }
            if ([] === $errors && !$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
                $errors[] = 'Trop de messages envoyés depuis ton adresse : réessaie dans une heure.';
            }
            if ([] === $errors) {
                $message = new ContactMessage($data['name'], $data['email'], $data['subject'], $data['message'], '' !== $data['about'] ? mb_substr($data['about'], 0, 300) : null, $user);
                $em->persist($message);
                $em->flush();
                try {
                    $mailer->send((new Email())
                        ->from(new Address($from, 'Catalogue des modules Dolibarr'))
                        ->to($to)
                        ->replyTo(new Address($data['email'], $data['name']))
                        ->subject(sprintf('[Catalogue] %s — %s', $message->getSubjectLabel(), $data['name']))
                        ->text(sprintf("%s <%s>%s\nSujet : %s%s\n\n%s\n\n— message n°%d, aussi dans l'administration du catalogue",
                            $data['name'], $data['email'], null !== $user ? ' (compte n°'.$user->getId().')' : '', $message->getSubjectLabel(),
                            null !== $message->getAbout() ? "\nÀ propos de : ".$message->getAbout() : '', $data['message'], $message->getId())));
                    $message->setMailed(true);
                    $em->flush();
                } catch (\Throwable $e) {
                    $logger->error('Message de contact non envoyé par mail', ['id' => $message->getId(), 'error' => $e->getMessage()]);
                }

                return $this->redirectToRoute('info_contact_sent');
            }
        }

        return $this->render('info/contact.html.twig', ['data' => $data, 'errors' => $errors, 'subjects' => ContactMessage::SUBJECTS,
            'captcha' => null === $user ? $captcha->generate($request->getSession()) : null]);
    }

    #[Route('/contact/envoye', name: 'info_contact_sent')]
    public function sent(): Response
    {
        return $this->render('info/contact_sent.html.twig');
    }

    #[Route('/admin/messages', name: 'admin_messages', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function messages(Request $request, EntityManagerInterface $em): Response
    {
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('messages', $request->request->getString('_token'))) {
            $m = $em->getRepository(ContactMessage::class)->find($request->request->getInt('id'));
            $m?->setHandled(!$m->isHandled());
            $em->flush();

            return $this->redirectToRoute('admin_messages');
        }

        return $this->render('info/messages.html.twig', ['messages' => $em->getRepository(ContactMessage::class)->findBy([], ['handled' => 'ASC', 'createdAt' => 'DESC'], 200)]);
    }
}
