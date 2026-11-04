<?php

namespace App\Controller\System;

use App\Controller\BaseController;
use App\Entity\System\SysNotice;
use App\Repository\System\SysNoticeRepository;
use App\Repository\System\SysUserNoticeRepository;
use App\Repository\System\SysUserRepository;
use App\Service\AuthService;
use App\Service\MercureService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('system/notices', name: 'system.notice.')]
class NoticeController extends BaseController
{
  private SysNoticeRepository $noticeRepo;
  private SysUserNoticeRepository $userNoticeRepo;
  private SysUserRepository $userRepo;
  private MercureService $mercureService;
  public function __construct(SysNoticeRepository $_noticeRepo, SysUserNoticeRepository $_userNoticeRepo, SysUserRepository $_userRepo, AuthService $_authService, MercureService $_mercureService)
  {
    parent::__construct($_authService);
    $this->noticeRepo = $_noticeRepo;
    $this->userNoticeRepo = $_userNoticeRepo;
    $this->userRepo = $_userRepo;
    $this->mercureService = $_mercureService;
  }


  #[Route('/page', name: 'page', methods: ['POST'])]
  public function page(Request $request): JsonResponse
  {
    $params = $request->toArray();
    if (isset($params['title'])  && !empty($params['title'])) {
      $params['title'] = ["LIKE" => $params['title']];
    }
    $data = $this->noticeRepo->page($params);
    return $this->success($data);
  }

  #[Route('/my-page', name: 'userPage', methods: ['POST'])]
  public function myPage(Request $request): JsonResponse
  {
    $params = $request->toArray();
    if ($this->getCurrUser()) {
      $params['userId'] = $this->getCurrUser()->getId();
    }
    $data = $this->userNoticeRepo->page($params);
    return $this->success($data);
  }

  #[Route('/{id}', name: 'set', methods: ['POST'], requirements: ['id' => '\d+'])]
  public function set(int $id, Request $request): JsonResponse
  {
    $data = $request->toArray();
    if (empty($data)) {
      return $this->error("参数错误");
    }
    if ($id == 0) {
      unset($data["id"]);
      $data["createBy"] = $this->getCurrUser()->getUsername();
      $notice = $this->noticeRepo->create($data);
    } else {
      $notice = $this->noticeRepo->update($id, $data);
      $data["publisher"] = $this->getCurrUser();
    }
    if ($notice) {
      return $this->success($notice->toArray());
    } else {
      return $this->error();
    }
  }

  #[Route('/{id}', name: 'get', methods: ['GET'], requirements: ['id' => '\d+'])]
  public function get(int $id): JsonResponse
  {
    $data = $this->noticeRepo->find($id);
    if ($data) {
      return $this->success($data->toArray());
    } else {
      return $this->error("数据不存在");
    }
  }


  #[Route('/detail/{id}', name: 'getFormData', methods: ['GET'])]
  public function getDetail(int $id): JsonResponse
  {
    $data = $this->noticeRepo->find($id);
    if ($data) {
      return $this->success($data->toArray());
    } else {
      return $this->error("数据不存在");
    }
  }

  #[Route('/read-all', name: 'read', methods: ['PUT'])]
  public function read(): JsonResponse
  {
    if (!$this->getCurrUser()) {
      return $this->error("用户不存在");
    }

    $this->userNoticeRepo->readAll($this->getCurrUser()->getId());

    return $this->success();
  }


  #[Route('/{id}/publish', name: 'publish', methods: ['PUT'])]
  public function publish(int $id): JsonResponse
  {
    $notice = $this->noticeRepo->find($id);
    if (!$notice) {
      return $this->error("数据不存在");
    }

    $notice->setPublishStatus(1)->setPublisher($this->getCurrUser());
    $this->noticeRepo->flush($notice);

    // 面向目标用户推送通知条目（私有 topic，仅收件人可订阅）
    $userIds = $this->resolveTargetUserIds($notice);
    if ($userIds) {
      $this->mercureService->userNotice($userIds, $notice->toArray());
    }
    // 全员可见的系统提示
    $this->mercureService->systemNotification($notice->getTitle(), $notice->getContent(), $notice->getLevelType());

    return $this->success($notice->toArray());
  }

  #[Route('/{id}/revoke', name: 'revoke', methods: ['PUT'])]
  public function revoke(int $id): JsonResponse
  {
    $notice = $this->noticeRepo->find($id);
    if (!$notice) {
      return $this->error("数据不存在");
    }

    // 先取收件人，再改状态，避免广播时读不到目标范围
    $userIds = $this->resolveTargetUserIds($notice);

    $notice->setPublishStatus(0);
    $this->noticeRepo->flush($notice);

    // 广播撤回，前端据此从通知列表移除
    if ($userIds) {
      $this->mercureService->noticeRevoke($userIds, $id);
    }

    return $this->success();
  }

  /**
   * 解析通知的收件用户 ID（targetType：1-全体用户 2-指定用户）
   *
   * @return int[]
   */
  private function resolveTargetUserIds(SysNotice $notice): array
  {
    if ((int) $notice->getTargetType() === 2) {
      $targetIds = $notice->getTargetUserIds();
      if (!$targetIds) return [];

      $ids = array_values(array_filter(array_map('intval', explode(",", $targetIds))));
      if (!$ids) return [];

      $users = $this->userRepo->findBy(['id' => $ids]);
      return array_map(fn($user) => $user->getId(), $users);
    }

    $users = $this->userRepo->findBy(['disableTime' => null]);
    return array_map(fn($user) => $user->getId(), $users);
  }

  #[Route('/{ids}', name: 'delete', methods: ['DELETE'], requirements: ['ids' => '\w+'])]
  public function delete(string $ids): JsonResponse
  {
    $result = $this->noticeRepo->delete(explode(",", $ids));
    if ($result) {
      return $this->success(["ids" => $result]);
    } else {
      return $this->error("删除失败");
    }
  }
}
