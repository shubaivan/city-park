<?php

namespace App\Controller;

use App\Command\TenantProposeCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Repository\TelegramUserRepository;
use App\Service\TenantConfirmation;
use SergiX44\Nutgram\Nutgram;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «🏠 Орендар / член родини: запит власнику» on the resident card — the same as `tenant:propose`. */
#[IsGranted('ROLE_ADMIN')]
class AdminTenantController extends AbstractController
{
    #[Route('/admin/users/{id}/tenant', name: 'app_admin_resident_tenant', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function propose(int $id, Request $request, TelegramUserRepository $users, AccountRepository $accounts, TenantConfirmation $tenants, Nutgram $bot): Response
    {
        $person = $users->find($id);

        if (!$person instanceof TelegramUser) {
            throw $this->createNotFoundException('Немає такого мешканця');
        }

        $account = $accounts->findOneBy(['account_number' => trim((string)$request->request->get('account_number'))]);

        if (!$this->isCsrfTokenValid('tenant-' . $id, (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла — оновіть її і спробуйте ще раз. Нічого не змінено.');
        } elseif (!$account instanceof Account) {
            $this->addFlash('error', 'Немає такого особового рахунку.');
        } else {
            $role = $request->request->get('role') === TelegramUser::ROLE_FAMILY ? TelegramUser::ROLE_FAMILY : TelegramUser::ROLE_TENANT;
            $result = $tenants->propose($bot, $person, $account, (string)$this->getUser()?->getUserIdentifier(), $role);
            $this->addFlash($result === TenantConfirmation::PROPOSED || $result === TenantConfirmation::NO_OWNER ? 'notice' : 'error', TenantProposeCommand::explain($result));
        }

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }
}
